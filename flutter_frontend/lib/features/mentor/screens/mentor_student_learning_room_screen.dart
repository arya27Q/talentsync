import 'dart:typed_data';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter_frontend/core/constants/app_colors.dart';
import 'package:flutter_frontend/core/network/api_client.dart';
import 'package:flutter_frontend/core/network/api_exception.dart';
import 'package:flutter_frontend/core/routes/app_routes.dart';
import 'package:flutter_frontend/core/utils/pdf_file_validator.dart';
import 'package:flutter_frontend/core/widgets/app_status_dialog.dart';
import 'package:flutter_frontend/features/mentor/data/mentor_api.dart';
import 'package:flutter_frontend/features/mentor/models/mentor_student.dart';
import 'package:flutter_frontend/features/mentor/widgets/mentor_ui.dart';
import 'package:url_launcher/url_launcher.dart';

class MentorStudentLearningRoomArgs {
  const MentorStudentLearningRoomArgs({
    required this.student,
    this.onSelectTab,
    this.initialTab = 1,
  });

  final MentorStudent student;
  final ValueChanged<int>? onSelectTab;
  final int initialTab;
}

class MentorStudentLearningRoomScreen extends StatefulWidget {
  const MentorStudentLearningRoomScreen({
    super.key,
    required this.student,
    this.onSelectTab,
    this.initialTab = 1,
  });

  final MentorStudent student;
  final ValueChanged<int>? onSelectTab;
  final int initialTab;

  @override
  State<MentorStudentLearningRoomScreen> createState() =>
      _MentorStudentLearningRoomScreenState();
}

class _MentorStudentLearningRoomScreenState
    extends State<MentorStudentLearningRoomScreen> {
  late int _selectedTab = widget.initialTab;
  late bool _recommended = widget.student.recommended;

  List<Map<String, dynamic>> _materials = const [];
  List<Map<String, dynamic>> _assignments = const [];
  List<Map<String, dynamic>> _projects = const [];
  List<Map<String, dynamic>> _portfolios = const [];
  List<Map<String, dynamic>> _certificates = const [];

  bool _loading = true;
  String? _loadError;

  @override
  void initState() {
    super.initState();
    _loadData();
  }

  Future<void> _loadData() async {
    final enrollmentId = widget.student.enrollmentId;
    if (enrollmentId == null) {
      setState(() {
        _loading = false;
        _loadError = 'Data pendaftaran sesi tidak tersedia.';
      });
      return;
    }

    setState(() {
      _loading = true;
      _loadError = null;
    });

    try {
      final results = await Future.wait<dynamic>([
        MentorApi.instance.assignments(enrollmentId),
        _safeStudentOverview(enrollmentId),
      ]);

      final assignments = results[0] as List<Map<String, dynamic>>;
      final overview = results[1] as Map<String, dynamic>;

      if (!mounted) return;
      setState(() {
        _assignments = assignments;
        _materials = ((overview['materials'] as List?) ?? const [])
            .whereType<Map<String, dynamic>>()
            .toList();
        _projects = ((overview['projects'] as List?) ?? const [])
            .whereType<Map<String, dynamic>>()
            .toList();
        _portfolios = ((overview['portfolios'] as List?) ?? const [])
            .whereType<Map<String, dynamic>>()
            .toList();
        _certificates = ((overview['certificates'] as List?) ?? const [])
            .whereType<Map<String, dynamic>>()
            .toList();
        _loading = false;
        _loadError = null;
      });
    } on ApiException catch (error) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _loadError = error.message;
      });
    }
  }

  Future<Map<String, dynamic>> _safeStudentOverview(int enrollmentId) async {
    try {
      return await MentorApi.instance.studentOverview(enrollmentId);
    } catch (_) {
      return const <String, dynamic>{};
    }
  }

  Future<void> _openExternalUrl(String? rawUrl) async {
    if (rawUrl == null || rawUrl.trim().isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Tautan berkas belum tersedia.')),
      );
      return;
    }
    final resolved = ApiClient.resolveMediaUrl(rawUrl) ?? rawUrl.trim();
    final uri = Uri.tryParse(resolved);
    if (uri == null ||
        !await launchUrl(uri, mode: LaunchMode.externalApplication)) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Tidak dapat membuka tautan berkas.')),
        );
      }
    }
  }

  List<String> get _tabs => [
    'Materi',
    'Tugas (${_assignments.length})',
    'Proyek',
    'Sertifikat',
  ];

  Color get _studentColor => switch (widget.student.initials) {
    'DL' => const Color(0xFF0F766E),
    'RH' => const Color(0xFFA03B1E),
    _ => AppColors.primaryNavy,
  };

  Future<void> _toggleRecommendation() async {
    final enrollmentId = widget.student.enrollmentId;
    if (enrollmentId == null || _recommended) return;
    final notes = TextEditingController();
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Beri endorsement'),
        content: TextField(
          controller: notes,
          maxLines: 3,
          decoration: const InputDecoration(labelText: 'Catatan untuk murid'),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('Batal'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Kirim'),
          ),
        ],
      ),
    );
    if (confirmed == true && mounted) {
      try {
        await MentorApi.instance.endorse(enrollmentId, notes.text.trim());
        if (!mounted) return;
        setState(() => _recommended = true);
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Endorsement berhasil disimpan.')),
        );
      } on ApiException catch (error) {
        if (mounted) {
          ScaffoldMessenger.of(
            context,
          ).showSnackBar(SnackBar(content: Text(error.message)));
        }
      }
    }
    notes.dispose();
  }

  Future<void> _showCreateMaterialDialog() async {
    final classId = widget.student.classId;
    if (classId == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Materi hanya dapat ditambahkan untuk kelas aktif.'),
        ),
      );
      return;
    }

    final titleCtrl = TextEditingController();
    final urlCtrl = TextEditingController();
    final descCtrl = TextEditingController();
    String selectedKind = 'link'; // 'link', 'pdf', 'video'
    String? pickedFileName;
    Uint8List? pickedFileBytes;

    final saved = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(18),
          ),
          title: const Text(
            'Bagikan Materi Baru',
            style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800),
          ),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                TextField(
                  controller: titleCtrl,
                  maxLength: 120,
                  decoration: const InputDecoration(
                    labelText: 'Judul materi',
                    hintText: 'Contoh: Modul Desain Sistem & Hand-off UMKM',
                  ),
                ),
                const SizedBox(height: 8),
                DropdownButtonFormField<String>(
                  initialValue: selectedKind,
                  decoration: const InputDecoration(labelText: 'Jenis materi'),
                  items: const [
                    DropdownMenuItem(value: 'link', child: Text('Tautan / Referensi')),
                    DropdownMenuItem(value: 'pdf', child: Text('Berkas PDF')),
                    DropdownMenuItem(value: 'video', child: Text('Video / Rekaman')),
                  ],
                  onChanged: (val) =>
                      setDialogState(() => selectedKind = val ?? 'link'),
                ),
                const SizedBox(height: 12),
                if (selectedKind == 'pdf') ...[
                  OutlinedButton.icon(
                    onPressed: () async {
                      final file = await FilePicker.pickFile(
                        dialogTitle: 'Pilih Berkas Materi (Wajib PDF)',
                        type: FileType.custom,
                        allowedExtensions: PdfFileValidator.allowedExtensions,
                      );
                      if (file == null) return;
                      final bytes = await file.readAsBytes();
                      final err = PdfFileValidator.validate(
                        fileName: file.name,
                        bytes: bytes,
                        maxBytes: 10 * 1024 * 1024,
                        documentLabel: 'Berkas materi',
                      );
                      if (err != null) {
                        if (ctx.mounted) {
                          await AppStatusDialog.showError(
                            ctx,
                            title: 'Format Berkas Tidak Valid',
                            message: err,
                          );
                        }
                        return;
                      }
                      setDialogState(() {
                        pickedFileName = file.name;
                        pickedFileBytes = bytes;
                      });
                    },
                    icon: const Icon(Icons.upload_file_rounded, size: 18),
                    label: Text(
                      pickedFileName ?? 'Pilih Berkas PDF (Maks 10 MB)',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  const SizedBox(height: 6),
                ] else
                  TextField(
                    controller: urlCtrl,
                    keyboardType: TextInputType.url,
                    decoration: const InputDecoration(
                      labelText: 'Tautan materi',
                      hintText: 'https://...',
                    ),
                  ),
                const SizedBox(height: 8),
                TextField(
                  controller: descCtrl,
                  maxLines: 2,
                  decoration: const InputDecoration(
                    labelText: 'Ringkasan (opsional)',
                    hintText: 'Poin penting yang perlu dipelajari murid',
                  ),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: const Text('Batal'),
            ),
            FilledButton(
              style: FilledButton.styleFrom(
                backgroundColor: AppColors.primaryNavy,
              ),
              onPressed: () => Navigator.pop(dialogContext, true),
              child: const Text('Bagikan'),
            ),
          ],
        ),
      ),
    );

    final title = titleCtrl.text.trim();
    final url = urlCtrl.text.trim();
    final desc = descCtrl.text.trim();
    titleCtrl.dispose();
    urlCtrl.dispose();
    descCtrl.dispose();

    if (saved != true || !mounted) return;
    if (title.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Judul materi tidak boleh kosong.')),
      );
      return;
    }
    if (selectedKind == 'pdf' && pickedFileBytes == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Pilih berkas PDF terlebih dahulu.')),
      );
      return;
    }
    if (selectedKind != 'pdf' && url.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Masukkan tautan materi terlebih dahulu.')),
      );
      return;
    }

    try {
      await MentorApi.instance.createMaterial(
        classId,
        title: title,
        kind: selectedKind,
        description: desc,
        resourceUrl: url.isEmpty ? null : url,
        fileName: pickedFileName,
        fileBytes: pickedFileBytes,
      );
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'Materi dibagikan ke Ruang Belajar dan pemberitahuan dikirim ke Chat murid.',
          ),
        ),
      );
      await _loadData();
    } on ApiException catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(error.message)));
      }
    }
  }

  Future<void> _showCreateAssignmentDialog() async {
    final classId = widget.student.classId;
    if (classId == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'Tugas hanya dapat dibuat untuk kelas mentoring aktif.',
          ),
        ),
      );
      return;
    }

    final titleCtrl = TextEditingController();
    final descCtrl = TextEditingController();
    final saved = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        title: const Text(
          'Beri Tugas Baru',
          style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800),
        ),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            TextField(
              controller: titleCtrl,
              maxLength: 120,
              decoration: const InputDecoration(
                labelText: 'Judul tugas',
                hintText: 'Contoh: Buat wireframe halaman kasir UMKM',
              ),
            ),
            const SizedBox(height: 8),
            TextField(
              controller: descCtrl,
              maxLength: 500,
              maxLines: 3,
              decoration: const InputDecoration(
                labelText: 'Instruksi / catatan (opsional)',
                hintText:
                    'Jelaskan kriteria & format (Tautan, PDF, atau Catatan)',
              ),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: const Text('Batal'),
          ),
          FilledButton(
            style: FilledButton.styleFrom(
              backgroundColor: AppColors.primaryNavy,
            ),
            onPressed: () => Navigator.pop(dialogContext, true),
            child: const Text('Kirim Tugas'),
          ),
        ],
      ),
    );

    final title = titleCtrl.text.trim();
    final desc = descCtrl.text.trim();
    titleCtrl.dispose();
    descCtrl.dispose();

    if (saved != true || !mounted) return;
    if (title.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Judul tugas tidak boleh kosong.')),
      );
      return;
    }

    try {
      await MentorApi.instance.createAssignment(classId, {
        'title': title,
        if (desc.isNotEmpty) 'description': desc,
      });
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'Tugas dikirim ke Ruang Belajar dan pemberitahuan tampil di Chat murid.',
          ),
        ),
      );
      await _loadData();
    } on ApiException catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(error.message)));
      }
    }
  }

  Widget _buildMaterialsTab() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SizedBox(
          width: double.infinity,
          child: FilledButton.icon(
            style: FilledButton.styleFrom(
              backgroundColor: AppColors.primaryNavy,
              padding: const EdgeInsets.symmetric(vertical: 13),
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(14),
              ),
            ),
            onPressed: _showCreateMaterialDialog,
            icon: const Icon(Icons.upload_file_rounded, size: 18),
            label: const Text(
              'Bagikan Materi Baru untuk Murid',
              style: TextStyle(fontWeight: FontWeight.w700),
            ),
          ),
        ),
        const SizedBox(height: 12),
        if (_materials.isEmpty)
          const _LearningEmptyState(
            message:
                'Belum ada materi pada kelas ini. Tekan "Bagikan Materi Baru" untuk mengirim modul PDF, video, atau tautan referensi.',
          )
        else
          for (final material in _materials) ...[
            _MaterialCard(
              material: material,
              onOpen: () => _openExternalUrl(material['resource_url'] as String?),
            ),
            const SizedBox(height: 12),
          ],
      ],
    );
  }

  Widget _buildTasksTab() {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        SizedBox(
          width: double.infinity,
          child: FilledButton.icon(
            style: FilledButton.styleFrom(
              backgroundColor: AppColors.primaryNavy,
              padding: const EdgeInsets.symmetric(vertical: 13),
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(14),
              ),
            ),
            onPressed: _showCreateAssignmentDialog,
            icon: const Icon(Icons.add_task_rounded, size: 18),
            label: const Text(
              'Beri Tugas Baru untuk Murid',
              style: TextStyle(fontWeight: FontWeight.w700),
            ),
          ),
        ),
        const SizedBox(height: 12),
        if (_assignments.isEmpty)
          const _LearningEmptyState(
            message:
                'Belum ada tugas untuk sesi ini. Tekan tombol "Beri Tugas Baru" di atas agar tugas langsung muncul di Ruang Belajar & Chat murid.',
          )
        else
          for (final assignment in _assignments) ...[
            _AssignmentCard(
              assignment: assignment,
              onReviewed: _loadData,
              onOpenAttachment: _openExternalUrl,
            ),
            const SizedBox(height: 12),
          ],
      ],
    );
  }

  Widget _buildProjectsTab() {
    if (_projects.isEmpty && _portfolios.isEmpty) {
      return const _LearningEmptyState(
        message:
            'Murid belum memiliki proyek UMKM aktif maupun portofolio terverifikasi. Setelah murid diterima pada proyek UMKM, progresnya akan tampil di sini.',
      );
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (_projects.isNotEmpty) ...[
          const Text(
            'Proyek UMKM Murid',
            style: TextStyle(
              fontSize: 14,
              fontWeight: FontWeight.w800,
              color: AppColors.darkSlate,
            ),
          ),
          const SizedBox(height: 10),
          for (final p in _projects) ...[
            _StudentProjectCard(project: p),
            const SizedBox(height: 12),
          ],
        ],
        if (_portfolios.isNotEmpty) ...[
          if (_projects.isNotEmpty) const SizedBox(height: 6),
          const Text(
            'Portofolio Terverifikasi Murid',
            style: TextStyle(
              fontSize: 14,
              fontWeight: FontWeight.w800,
              color: AppColors.darkSlate,
            ),
          ),
          const SizedBox(height: 10),
          for (final pf in _portfolios) ...[
            _StudentPortfolioCard(portfolio: pf),
            const SizedBox(height: 12),
          ],
        ],
      ],
    );
  }

  Widget _buildCertificatesTab() {
    if (_certificates.isEmpty) {
      return const _LearningEmptyState(
        message:
            'Murid belum memiliki sertifikat tercatat. Sertifikat dari proyek selesai, mentoring, dan endorsement akan muncul otomatis di sini.',
      );
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (final cert in _certificates) ...[
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(16),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(18),
              border: Border.all(color: AppColors.borderSlate),
            ),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Container(
                  width: 44,
                  height: 44,
                  decoration: BoxDecoration(
                    color: const Color(0xFFFEF3C7),
                    borderRadius: BorderRadius.circular(12),
                  ),
                  child: const Icon(
                    Icons.workspace_premium_rounded,
                    color: AppColors.accentAmberDeep,
                    size: 22,
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        (cert['title'] as String?) ?? 'Sertifikat TalentSync',
                        style: const TextStyle(
                          fontSize: 14.5,
                          fontWeight: FontWeight.w800,
                          color: AppColors.darkSlate,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        '${cert['issuer_name'] ?? 'TalentSync'} · ${cert['category_label'] ?? 'Terverifikasi'}',
                        style: const TextStyle(
                          fontSize: 12,
                          color: AppColors.secondarySlate,
                        ),
                      ),
                      if (((cert['certificate_code'] as String?) ?? '')
                          .isNotEmpty) ...[
                        const SizedBox(height: 6),
                        Container(
                          padding: const EdgeInsets.symmetric(
                            horizontal: 8,
                            vertical: 3,
                          ),
                          decoration: BoxDecoration(
                            color: AppColors.canvasWhite,
                            borderRadius: BorderRadius.circular(6),
                          ),
                          child: Text(
                            'Kode: ${cert['certificate_code']}',
                            style: const TextStyle(
                              fontSize: 11,
                              fontWeight: FontWeight.w700,
                              color: AppColors.primaryNavy,
                            ),
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 12),
        ],
      ],
    );
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    backgroundColor: AppColors.canvasWhite,
    body: SafeArea(
      bottom: false,
      child: Column(
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 12, 20, 12),
            child: Row(
              children: [
                Semantics(
                  button: true,
                  label: 'Kembali',
                  child: InkWell(
                    borderRadius: BorderRadius.circular(16),
                    onTap: () => Navigator.pop(context),
                    child: Container(
                      width: 44,
                      height: 44,
                      decoration: BoxDecoration(
                        color: Colors.white,
                        borderRadius: BorderRadius.circular(16),
                        border: Border.all(color: AppColors.borderSlate),
                        boxShadow: [
                          BoxShadow(
                            color: AppColors.darkSlate.withValues(alpha: 0.04),
                            blurRadius: 8,
                            offset: const Offset(0, 2),
                          ),
                        ],
                      ),
                      alignment: Alignment.center,
                      child: const Icon(
                        Icons.keyboard_arrow_left_rounded,
                        color: AppColors.darkSlate,
                        size: 26,
                      ),
                    ),
                  ),
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'Ruang Belajar Murid',
                        style: TextStyle(
                          color: AppColors.darkSlate,
                          fontSize: 20,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 2),
                      Text(
                        '${widget.student.name} · ${widget.student.focus}',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(
                          color: AppColors.secondarySlate,
                          fontSize: 12,
                        ),
                      ),
                    ],
                  ),
                ),
                Semantics(
                  button: true,
                  label: 'Chat dengan ${widget.student.name}',
                  child: InkWell(
                    borderRadius: BorderRadius.circular(16),
                    onTap: () => Navigator.pushNamed(
                      context,
                      AppRoutes.mentorStudentChat,
                      arguments: widget.student,
                    ),
                    child: Container(
                      width: 44,
                      height: 44,
                      decoration: BoxDecoration(
                        color: Colors.white,
                        borderRadius: BorderRadius.circular(16),
                        border: Border.all(color: AppColors.borderSlate),
                        boxShadow: [
                          BoxShadow(
                            color: AppColors.darkSlate.withValues(alpha: 0.04),
                            blurRadius: 8,
                            offset: const Offset(0, 2),
                          ),
                        ],
                      ),
                      alignment: Alignment.center,
                      child: const Icon(
                        Icons.chat_bubble_outline_rounded,
                        color: AppColors.darkSlate,
                        size: 20,
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),

          Expanded(
            child: RefreshIndicator(
              onRefresh: _loadData,
              color: AppColors.primaryNavy,
              child: ListView(
                padding: const EdgeInsets.fromLTRB(20, 6, 20, 120),
                children: [
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.all(16),
                    decoration: BoxDecoration(
                      color: Colors.white,
                      borderRadius: BorderRadius.circular(22),
                      border: Border.all(
                        color: AppColors.borderSlate.withValues(alpha: 0.8),
                      ),
                      boxShadow: [
                        BoxShadow(
                          color: AppColors.darkSlate.withValues(alpha: 0.04),
                          blurRadius: 14,
                          offset: const Offset(0, 4),
                        ),
                      ],
                    ),
                    child: Row(
                      children: [
                        Container(
                          width: 52,
                          height: 52,
                          decoration: BoxDecoration(
                            color: _studentColor,
                            borderRadius: BorderRadius.circular(16),
                          ),
                          alignment: Alignment.center,
                          child: Text(
                            widget.student.initials,
                            style: const TextStyle(
                              color: Colors.white,
                              fontWeight: FontWeight.w800,
                              fontSize: 16,
                            ),
                          ),
                        ),
                        const SizedBox(width: 12),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                widget.student.name,
                                style: const TextStyle(
                                  color: AppColors.darkSlate,
                                  fontSize: 16,
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                              const SizedBox(height: 3),
                              Text(
                                '${widget.student.sessions} sesi · ${_projects.length} proyek UMKM · ${_certificates.length} sertifikat',
                                style: const TextStyle(
                                  color: AppColors.secondarySlate,
                                  fontSize: 12,
                                ),
                              ),
                            ],
                          ),
                        ),
                        Semantics(
                          button: true,
                          label: 'Status rekomendasi ke UMKM',
                          child: InkWell(
                            borderRadius: BorderRadius.circular(12),
                            onTap: _toggleRecommendation,
                            child: Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 12,
                                vertical: 7,
                              ),
                              decoration: BoxDecoration(
                                color: const Color(0xFFFFF7ED),
                                borderRadius: BorderRadius.circular(12),
                              ),
                              child: Row(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  const Icon(
                                    Icons.thumb_up_alt_rounded,
                                    color: Color(0xFFC2410C),
                                    size: 15,
                                  ),
                                  const SizedBox(width: 5),
                                  Text(
                                    _recommended ? 'Ke UMKM' : 'Rekomendasikan',
                                    style: const TextStyle(
                                      color: Color(0xFFC2410C),
                                      fontWeight: FontWeight.w800,
                                      fontSize: 12,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(height: 14),

                  Container(
                    padding: const EdgeInsets.all(4),
                    decoration: BoxDecoration(
                      color: Colors.white,
                      borderRadius: BorderRadius.circular(24),
                      border: Border.all(color: AppColors.borderSlate),
                    ),
                    child: Row(
                      children: List.generate(_tabs.length, (index) {
                        final selected = _selectedTab == index;
                        return Expanded(
                          child: Semantics(
                            button: true,
                            selected: selected,
                            child: InkWell(
                              borderRadius: BorderRadius.circular(20),
                              onTap: () => setState(() => _selectedTab = index),
                              child: Container(
                                padding: const EdgeInsets.symmetric(
                                  vertical: 10,
                                ),
                                decoration: BoxDecoration(
                                  color: selected
                                      ? AppColors.primaryNavy
                                      : Colors.transparent,
                                  borderRadius: BorderRadius.circular(20),
                                  boxShadow: selected
                                      ? [
                                          BoxShadow(
                                            color: AppColors.primaryNavy
                                                .withValues(alpha: 0.2),
                                            blurRadius: 8,
                                            offset: const Offset(0, 3),
                                          ),
                                        ]
                                      : null,
                                ),
                                alignment: Alignment.center,
                                child: FittedBox(
                                  fit: BoxFit.scaleDown,
                                  child: Text(
                                    _tabs[index],
                                    maxLines: 1,
                                    style: TextStyle(
                                      color: selected
                                          ? Colors.white
                                          : AppColors.secondarySlate,
                                      fontWeight: selected
                                          ? FontWeight.w800
                                          : FontWeight.w600,
                                      fontSize: 12,
                                    ),
                                  ),
                                ),
                              ),
                            ),
                          ),
                        );
                      }),
                    ),
                  ),
                  const SizedBox(height: 14),

                  if (_loading)
                    const Center(
                      child: Padding(
                        padding: EdgeInsets.all(24),
                        child: CircularProgressIndicator(),
                      ),
                    )
                  else if (_loadError != null)
                    _LearningEmptyState(
                      message: _loadError!,
                      onRetry: _loadData,
                    )
                  else if (_selectedTab == 0)
                    _buildMaterialsTab()
                  else if (_selectedTab == 1)
                    _buildTasksTab()
                  else if (_selectedTab == 2)
                    _buildProjectsTab()
                  else
                    _buildCertificatesTab(),
                ],
              ),
            ),
          ),
        ],
      ),
    ),
    bottomNavigationBar: MentorBottomNav(
      selectedIndex: 2,
      onSelected: (index) {
        if (widget.onSelectTab == null) {
          Navigator.pop(context, index);
          return;
        }
        widget.onSelectTab!(index);
        Navigator.popUntil(context, (route) => route.isFirst);
      },
    ),
  );
}

class _MaterialCard extends StatelessWidget {
  const _MaterialCard({required this.material, required this.onOpen});

  final Map<String, dynamic> material;
  final VoidCallback onOpen;

  @override
  Widget build(BuildContext context) {
    final kind = (material['kind'] as String?) ?? 'link';
    final icon = kind == 'pdf'
        ? Icons.picture_as_pdf_rounded
        : kind == 'video'
        ? Icons.play_circle_filled_rounded
        : Icons.link_rounded;
    final metaLabel = (material['meta_label'] as String?) ?? kind.toUpperCase();

    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: AppColors.borderSlate),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 42,
                height: 42,
                decoration: BoxDecoration(
                  color: AppColors.lightBlueSurface,
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Icon(icon, color: AppColors.primaryNavy, size: 22),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      (material['title'] as String?) ?? 'Materi Bimbingan',
                      style: const TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 14.5,
                        color: AppColors.darkSlate,
                      ),
                    ),
                    const SizedBox(height: 3),
                    Text(
                      metaLabel,
                      style: const TextStyle(
                        fontSize: 11.5,
                        color: AppColors.secondarySlate,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
          if (((material['description'] as String?) ?? '').isNotEmpty) ...[
            const SizedBox(height: 8),
            Text(
              material['description'] as String,
              style: const TextStyle(
                fontSize: 12.5,
                color: AppColors.secondarySlate,
                height: 1.4,
              ),
            ),
          ],
          const SizedBox(height: 10),
          SizedBox(
            width: double.infinity,
            child: OutlinedButton.icon(
              style: OutlinedButton.styleFrom(
                foregroundColor: AppColors.primaryNavy,
                side: const BorderSide(color: AppColors.borderSlate),
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(12),
                ),
              ),
              onPressed: onOpen,
              icon: const Icon(Icons.open_in_new_rounded, size: 16),
              label: const Text(
                'Buka Materi',
                style: TextStyle(fontWeight: FontWeight.w700),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _StudentProjectCard extends StatelessWidget {
  const _StudentProjectCard({required this.project});

  final Map<String, dynamic> project;

  @override
  Widget build(BuildContext context) {
    final status = (project['status'] as String?) ?? 'in_progress';
    final isCompleted = status == 'completed';
    final progress = (project['progress_percent'] as num?)?.toInt() ?? 0;
    final msmeName =
        (project['msme_name'] as String?) ??
        ((project['msme'] is Map
            ? (project['msme'] as Map)['business_name'] as String?
            : null)) ??
        'Mitra UMKM';
    final category = (project['category'] as String?) ?? 'Proyek UMKM';
    final rewardTc = (project['reward_tc'] as num?)?.toInt() ?? 0;
    final nextMilestone = (project['next_milestone'] as String?) ?? '';

    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: AppColors.borderSlate),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  (project['title'] as String?) ?? 'Proyek UMKM',
                  style: const TextStyle(
                    fontWeight: FontWeight.w800,
                    fontSize: 14.5,
                    color: AppColors.darkSlate,
                  ),
                ),
              ),
              const SizedBox(width: 8),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
                decoration: BoxDecoration(
                  color: isCompleted
                      ? AppColors.lightGreenSurface
                      : AppColors.lightBlueSurface,
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(
                  isCompleted ? 'Selesai' : 'Berjalan · $progress%',
                  style: TextStyle(
                    fontSize: 11,
                    fontWeight: FontWeight.w800,
                    color: isCompleted
                        ? AppColors.successGreen
                        : AppColors.primaryNavy,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 6),
          Text(
            '$msmeName · $category · $rewardTc TC',
            style: const TextStyle(
              fontSize: 12,
              color: AppColors.secondarySlate,
            ),
          ),
          if (!isCompleted && nextMilestone.isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(
              'Tahap aktif: $nextMilestone',
              style: const TextStyle(
                fontSize: 12,
                fontWeight: FontWeight.w600,
                color: AppColors.primaryNavy,
              ),
            ),
          ],
          const SizedBox(height: 10),
          ClipRRect(
            borderRadius: BorderRadius.circular(6),
            child: LinearProgressIndicator(
              value: (progress / 100).clamp(0.0, 1.0),
              backgroundColor: AppColors.canvasWhite,
              valueColor: AlwaysStoppedAnimation<Color>(
                isCompleted ? AppColors.successGreen : AppColors.primaryNavy,
              ),
              minHeight: 6,
            ),
          ),
        ],
      ),
    );
  }
}

class _StudentPortfolioCard extends StatelessWidget {
  const _StudentPortfolioCard({required this.portfolio});

  final Map<String, dynamic> portfolio;

  @override
  Widget build(BuildContext context) {
    final rating = (portfolio['rating'] as num?)?.toDouble();
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: AppColors.borderSlate),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  (portfolio['title'] as String?) ?? 'Studi Kasus Portofolio',
                  style: const TextStyle(
                    fontWeight: FontWeight.w800,
                    fontSize: 14,
                    color: AppColors.darkSlate,
                  ),
                ),
              ),
              if (rating != null && rating > 0)
                Row(
                  children: [
                    const Icon(
                      Icons.star_rounded,
                      size: 16,
                      color: AppColors.accentAmberGold,
                    ),
                    const SizedBox(width: 3),
                    Text(
                      rating.toStringAsFixed(1),
                      style: const TextStyle(
                        fontSize: 12,
                        fontWeight: FontWeight.w800,
                        color: AppColors.darkSlate,
                      ),
                    ),
                  ],
                ),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            '${portfolio['client_name'] ?? 'UMKM'} · ${portfolio['category'] ?? 'Portofolio'}',
            style: const TextStyle(
              fontSize: 12,
              color: AppColors.secondarySlate,
            ),
          ),
          if (((portfolio['result_summary'] as String?) ?? '').isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(
              portfolio['result_summary'] as String,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: const TextStyle(
                fontSize: 12.5,
                color: AppColors.secondarySlate,
                height: 1.4,
              ),
            ),
          ],
        ],
      ),
    );
  }
}

class _LearningEmptyState extends StatelessWidget {
  const _LearningEmptyState({required this.message, this.onRetry});

  final String message;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.all(20),
    decoration: BoxDecoration(
      color: Colors.white,
      borderRadius: BorderRadius.circular(18),
      border: Border.all(color: AppColors.borderSlate),
    ),
    child: Column(
      children: [
        Text(
          message,
          textAlign: TextAlign.center,
          style: const TextStyle(color: AppColors.secondarySlate, height: 1.45),
        ),
        if (onRetry != null)
          TextButton(onPressed: onRetry, child: const Text('Coba lagi')),
      ],
    ),
  );
}

class _AssignmentCard extends StatelessWidget {
  const _AssignmentCard({
    required this.assignment,
    required this.onReviewed,
    required this.onOpenAttachment,
  });

  final Map<String, dynamic> assignment;
  final VoidCallback onReviewed;
  final ValueChanged<String?> onOpenAttachment;

  @override
  Widget build(BuildContext context) {
    final submissions = (assignment['submissions'] as List? ?? const [])
        .whereType<Map<String, dynamic>>()
        .toList();
    final due = DateTime.tryParse(assignment['due_at'] as String? ?? '');
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: AppColors.borderSlate),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            assignment['title'] as String? ?? 'Tugas',
            style: const TextStyle(
              fontWeight: FontWeight.w800,
              color: AppColors.darkSlate,
            ),
          ),
          if ((assignment['description'] as String? ?? '').isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(
              assignment['description'] as String,
              style: const TextStyle(color: AppColors.secondarySlate),
            ),
          ],
          const SizedBox(height: 8),
          Text(
            due == null
                ? 'Tanpa tenggat'
                : 'Tenggat ${due.toLocal().toString().substring(0, 16)}',
            style: const TextStyle(
              fontSize: 12,
              color: AppColors.secondarySlate,
            ),
          ),
          const Divider(height: 20),
          if (submissions.isEmpty)
            const Text(
              'Belum ada pengumpulan tugas.',
              style: TextStyle(color: AppColors.secondarySlate),
            )
          else
            for (final submission in submissions)
              _SubmissionRow(
                submission: submission,
                onReviewed: onReviewed,
                onOpenAttachment: onOpenAttachment,
              ),
        ],
      ),
    );
  }
}

class _SubmissionRow extends StatelessWidget {
  const _SubmissionRow({
    required this.submission,
    required this.onReviewed,
    required this.onOpenAttachment,
  });

  final Map<String, dynamic> submission;
  final VoidCallback onReviewed;
  final ValueChanged<String?> onOpenAttachment;

  @override
  Widget build(BuildContext context) {
    final status = submission['status'] as String? ?? 'submitted';
    final format =
        (submission['submission_format'] as String?) ??
        (((submission['deliverable_url'] as String?) ?? '').isNotEmpty
            ? 'link'
            : 'note');
    final formatLabel = switch (format) {
      'file' => 'Berkas PDF',
      'note' => 'Catatan',
      _ => 'Tautan',
    };
    final statusLabel = switch (status) {
      'reviewed' || 'graded' => 'Dinilai (${submission['score'] ?? '-'}/100)',
      'revision_requested' => 'Perlu Revisi',
      _ => 'Menunggu Nilai',
    };
    final deliverableUrl = submission['deliverable_url'] as String?;
    final fileName = submission['file_name'] as String?;
    final notes = (submission['submission_notes'] as String?)?.trim() ?? '';

    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: AppColors.canvasWhite,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: AppColors.borderSlate),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  '${submission['student_name'] ?? 'Murid'}',
                  style: const TextStyle(
                    fontSize: 13.5,
                    fontWeight: FontWeight.w800,
                    color: AppColors.darkSlate,
                  ),
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                decoration: BoxDecoration(
                  color: AppColors.lightBlueSurface,
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(
                  formatLabel,
                  style: const TextStyle(
                    fontSize: 11,
                    fontWeight: FontWeight.w700,
                    color: AppColors.primaryNavy,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            statusLabel,
            style: const TextStyle(
              fontSize: 12,
              fontWeight: FontWeight.w600,
              color: AppColors.secondarySlate,
            ),
          ),
          if (notes.isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(
              notes,
              style: const TextStyle(
                fontSize: 12.5,
                color: AppColors.darkSlate,
                height: 1.4,
              ),
            ),
          ],
          const SizedBox(height: 10),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              if (deliverableUrl != null && deliverableUrl.isNotEmpty)
                OutlinedButton.icon(
                  style: OutlinedButton.styleFrom(
                    foregroundColor: AppColors.primaryNavy,
                    side: const BorderSide(color: AppColors.borderSlate),
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(10),
                    ),
                  ),
                  onPressed: () => onOpenAttachment(deliverableUrl),
                  icon: Icon(
                    format == 'file'
                        ? Icons.picture_as_pdf_rounded
                        : Icons.open_in_new_rounded,
                    size: 15,
                  ),
                  label: Text(
                    fileName ?? 'Buka Lampiran',
                    style: const TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
              if (submission['id'] is int && status == 'submitted')
                FilledButton.icon(
                  style: FilledButton.styleFrom(
                    backgroundColor: AppColors.primaryNavy,
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(10),
                    ),
                  ),
                  onPressed: () => _review(context, submission['id'] as int),
                  icon: const Icon(Icons.rate_review_rounded, size: 15),
                  label: const Text(
                    'Nilai Tugas',
                    style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700),
                  ),
                ),
            ],
          ),
        ],
      ),
    );
  }

  Future<void> _review(BuildContext context, int id) async {
    final scoreController = TextEditingController();
    final feedbackController = TextEditingController();
    var decision = 'reviewed';
    final result = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => StatefulBuilder(
        builder: (context, setState) => AlertDialog(
          title: const Text('Nilai pengumpulan'),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(
                controller: scoreController,
                keyboardType: TextInputType.number,
                decoration: const InputDecoration(labelText: 'Nilai (0-100)'),
              ),
              TextField(
                controller: feedbackController,
                maxLines: 3,
                decoration: const InputDecoration(labelText: 'Umpan balik'),
              ),
              DropdownButton<String>(
                value: decision,
                isExpanded: true,
                items: const [
                  DropdownMenuItem(
                    value: 'reviewed',
                    child: Text('Selesai dinilai'),
                  ),
                  DropdownMenuItem(
                    value: 'revision_requested',
                    child: Text('Minta revisi'),
                  ),
                ],
                onChanged: (value) =>
                    setState(() => decision = value ?? 'reviewed'),
              ),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: const Text('Batal'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: const Text('Simpan'),
            ),
          ],
        ),
      ),
    );
    if (result == true && context.mounted) {
      final score = int.tryParse(scoreController.text);
      if (score == null || feedbackController.text.trim().length < 3) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Isi nilai dan umpan balik minimal 3 karakter.'),
          ),
        );
      } else {
        try {
          await MentorApi.instance.reviewSubmission(
            submissionId: id,
            score: score,
            feedback: feedbackController.text.trim(),
            decision: decision,
          );
          if (context.mounted) {
            ScaffoldMessenger.of(context).showSnackBar(
              const SnackBar(
                content: Text('Penilaian tersimpan & dikirim ke murid.'),
              ),
            );
            onReviewed();
          }
        } on ApiException catch (error) {
          if (context.mounted) {
            ScaffoldMessenger.of(
              context,
            ).showSnackBar(SnackBar(content: Text(error.message)));
          }
        }
      }
    }
    scoreController.dispose();
    feedbackController.dispose();
  }
}
