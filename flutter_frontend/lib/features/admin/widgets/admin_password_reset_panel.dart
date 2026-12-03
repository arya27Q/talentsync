import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_frontend/core/constants/app_colors.dart';
import 'package:flutter_frontend/core/network/api_exception.dart';
import 'package:flutter_frontend/features/admin/data/admin_api.dart';

class AdminPasswordResetPanel extends StatefulWidget {
  const AdminPasswordResetPanel({
    super.key,
    required this.api,
    required this.onNotify,
    this.onQueueChanged,
  });

  final AdminApi api;
  final void Function(String message, {bool isError}) onNotify;
  final VoidCallback? onQueueChanged;

  @override
  State<AdminPasswordResetPanel> createState() =>
      _AdminPasswordResetPanelState();
}

class _AdminPasswordResetPanelState extends State<AdminPasswordResetPanel> {
  bool _loading = true;
  String? _error;
  String _statusFilter = 'all';
  final TextEditingController _searchCtrl = TextEditingController();
  List<Map<String, dynamic>> _items = const [];
  Map<String, dynamic> _summary = const {};
  int? _busyRequestId;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _searchCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final data = await widget.api.passwordResetRequests(
        status: _statusFilter,
        search: _searchCtrl.text.trim(),
      );
      if (!mounted) return;
      setState(() {
        _items = ((data['items'] as List?) ?? const [])
            .whereType<Map<String, dynamic>>()
            .toList(growable: false);
        _summary = (data['summary'] as Map<String, dynamic>?) ?? const {};
      });
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } catch (_) {
      if (mounted) {
        setState(
          () => _error = 'Gagal memuat antrean permintaan reset kata sandi.',
        );
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _issueCode(Map<String, dynamic> item) async {
    final id = (item['id'] as num?)?.toInt();
    if (id == null || _busyRequestId != null) return;
    setState(() => _busyRequestId = id);
    try {
      final issued = await widget.api.issuePasswordResetCode(id);
      if (!mounted) return;
      final code =
          (issued['code'] as String?) ??
          (issued['active_code'] as String?) ??
          '';
      widget.onQueueChanged?.call();
      await _load();
      if (!mounted) return;
      if (code.isNotEmpty) {
        await _showIssuedCodeDialog(
          userName: (item['user_name'] as String?) ?? 'Pengguna',
          email: (item['email'] as String?) ?? '',
          code: code,
        );
      } else {
        widget.onNotify('Kode reset 6 digit berhasil diterbitkan.');
      }
    } on ApiException catch (e) {
      if (mounted) widget.onNotify(e.message, isError: true);
    } catch (_) {
      if (mounted) {
        widget.onNotify('Gagal menerbitkan kode reset.', isError: true);
      }
    } finally {
      if (mounted) setState(() => _busyRequestId = null);
    }
  }

  Future<void> _reject(Map<String, dynamic> item) async {
    final id = (item['id'] as num?)?.toInt();
    if (id == null || _busyRequestId != null) return;
    final notesCtrl = TextEditingController();
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        title: const Text(
          'Tolak Permintaan Reset Sandi?',
          style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800),
        ),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'Permintaan atas nama ${item['user_name'] ?? 'Pengguna'} (${item['email'] ?? ''}) akan ditolak.',
              style: const TextStyle(
                fontSize: 13,
                color: AppColors.secondarySlate,
              ),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: notesCtrl,
              maxLength: 200,
              decoration: InputDecoration(
                labelText: 'Alasan penolakan (opsional)',
                filled: true,
                fillColor: AppColors.canvasWhite,
                border: OutlineInputBorder(
                  borderRadius: BorderRadius.circular(12),
                ),
              ),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: const Text('Batal'),
          ),
          FilledButton(
            style: FilledButton.styleFrom(
              backgroundColor: const Color(0xFFDC2626),
            ),
            onPressed: () => Navigator.pop(ctx, true),
            child: const Text('Tolak Permintaan'),
          ),
        ],
      ),
    );
    final reason = notesCtrl.text.trim();
    notesCtrl.dispose();
    if (confirmed != true) return;

    setState(() => _busyRequestId = id);
    try {
      await widget.api.rejectPasswordReset(id, adminNotes: reason);
      if (!mounted) return;
      widget.onNotify('Permintaan reset kata sandi ditolak.');
      widget.onQueueChanged?.call();
      await _load();
    } on ApiException catch (e) {
      if (mounted) widget.onNotify(e.message, isError: true);
    } catch (_) {
      if (mounted) {
        widget.onNotify('Gagal menolak permintaan.', isError: true);
      }
    } finally {
      if (mounted) setState(() => _busyRequestId = null);
    }
  }

  Future<void> _showIssuedCodeDialog({
    required String userName,
    required String email,
    required String code,
  }) async {
    await showDialog<void>(
      context: context,
      builder: (ctx) => AlertDialog(
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
        title: const Row(
          children: [
            Icon(Icons.lock_reset_rounded, color: AppColors.primaryNavy),
            SizedBox(width: 8),
            Expanded(
              child: Text(
                'Kode Reset Diterbitkan',
                style: TextStyle(fontSize: 16, fontWeight: FontWeight.w800),
              ),
            ),
          ],
        ),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'Kirimkan kode 6 digit berikut kepada $userName ($email). Kode berlaku selama 15 menit dan hanya dapat dipakai 1 kali.',
              style: const TextStyle(
                fontSize: 13,
                color: AppColors.secondarySlate,
                height: 1.4,
              ),
            ),
            const SizedBox(height: 16),
            Container(
              width: double.infinity,
              padding: const EdgeInsets.symmetric(vertical: 16, horizontal: 12),
              decoration: BoxDecoration(
                color: AppColors.lightBlueSurface,
                borderRadius: BorderRadius.circular(14),
                border: Border.all(
                  color: AppColors.primaryNavy.withValues(alpha: 0.25),
                ),
              ),
              child: Center(
                child: SelectableText(
                  code.split('').join(' '),
                  style: const TextStyle(
                    fontSize: 28,
                    fontWeight: FontWeight.w900,
                    letterSpacing: 4,
                    color: AppColors.primaryNavy,
                  ),
                ),
              ),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: const Text('Tutup'),
          ),
          FilledButton.icon(
            style: FilledButton.styleFrom(
              backgroundColor: AppColors.primaryNavy,
            ),
            onPressed: () async {
              await Clipboard.setData(ClipboardData(text: code));
              if (ctx.mounted) Navigator.pop(ctx);
              widget.onNotify('Kode reset $code disalin ke clipboard.');
            },
            icon: const Icon(Icons.copy_rounded, size: 16),
            label: const Text('Salin Kode'),
          ),
        ],
      ),
    );
  }

  Future<void> _copyCode(String code) async {
    await Clipboard.setData(ClipboardData(text: code));
    widget.onNotify('Kode reset $code disalin ke clipboard.');
  }

  @override
  Widget build(BuildContext context) {
    final pendingCount = (_summary['pending'] as num?)?.toInt() ?? 0;
    final activeCount = (_summary['code_issued'] as num?)?.toInt() ?? 0;
    final completedCount = (_summary['completed'] as num?)?.toInt() ?? 0;
    final closedCount =
        ((_summary['rejected'] as num?)?.toInt() ?? 0) +
        ((_summary['expired'] as num?)?.toInt() ?? 0);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        // KPI strip
        Wrap(
          spacing: 12,
          runSpacing: 12,
          children: [
            _kpiTile(
              'Menunggu Kode',
              '$pendingCount',
              const Color(0xFFD97706),
              const Color(0xFFFFFBEB),
            ),
            _kpiTile(
              'Kode Aktif (15 mnt)',
              '$activeCount',
              AppColors.primaryNavy,
              AppColors.lightBlueSurface,
            ),
            _kpiTile(
              'Selesai Direset',
              '$completedCount',
              const Color(0xFF059669),
              const Color(0xFFECFDF5),
            ),
            _kpiTile(
              'Ditolak / Kedaluwarsa',
              '$closedCount',
              const Color(0xFF64748B),
              const Color(0xFFF1F5F9),
            ),
          ],
        ),
        const SizedBox(height: 18),

        // Filter & Search bar
        Container(
          width: double.infinity,
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: Colors.white,
            borderRadius: BorderRadius.circular(18),
            border: Border.all(color: const Color(0xFFE3EAF4)),
          ),
          child: Wrap(
            spacing: 10,
            runSpacing: 10,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              for (final entry in const [
                ('all', 'Semua'),
                ('pending', 'Menunggu'),
                ('code_issued', 'Kode Aktif'),
                ('completed', 'Selesai'),
                ('rejected', 'Ditolak'),
              ])
                ChoiceChip(
                  label: Text(entry.$2),
                  selected: _statusFilter == entry.$1,
                  selectedColor: AppColors.primaryNavy,
                  labelStyle: TextStyle(
                    fontWeight: FontWeight.w700,
                    fontSize: 12.5,
                    color: _statusFilter == entry.$1
                        ? Colors.white
                        : AppColors.darkSlate,
                  ),
                  onSelected: (_) {
                    setState(() => _statusFilter = entry.$1);
                    _load();
                  },
                ),
              SizedBox(
                width: 240,
                child: TextField(
                  controller: _searchCtrl,
                  onSubmitted: (_) => _load(),
                  decoration: InputDecoration(
                    isDense: true,
                    hintText: 'Cari nama atau email...',
                    prefixIcon: const Icon(Icons.search_rounded, size: 18),
                    filled: true,
                    fillColor: AppColors.canvasWhite,
                    border: OutlineInputBorder(
                      borderRadius: BorderRadius.circular(12),
                      borderSide: const BorderSide(
                        color: AppColors.borderSlate,
                      ),
                    ),
                  ),
                ),
              ),
              FilledButton.icon(
                style: FilledButton.styleFrom(
                  backgroundColor: AppColors.primaryNavy,
                ),
                onPressed: _loading ? null : _load,
                icon: const Icon(Icons.refresh_rounded, size: 16),
                label: const Text('Muat Ulang'),
              ),
            ],
          ),
        ),
        const SizedBox(height: 16),

        if (_loading)
          const Center(
            child: Padding(
              padding: EdgeInsets.all(36),
              child: CircularProgressIndicator(),
            ),
          )
        else if (_error != null)
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(20),
            decoration: BoxDecoration(
              color: const Color(0xFFFEF2F2),
              borderRadius: BorderRadius.circular(16),
              border: Border.all(color: const Color(0xFFFECACA)),
            ),
            child: Text(
              _error!,
              style: const TextStyle(
                color: Color(0xFF991B1B),
                fontWeight: FontWeight.w600,
              ),
            ),
          )
        else if (_items.isEmpty)
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(32),
            decoration: BoxDecoration(
              color: Colors.white,
              borderRadius: BorderRadius.circular(18),
              border: Border.all(color: const Color(0xFFE3EAF4)),
            ),
            child: const Column(
              children: [
                Icon(
                  Icons.lock_open_rounded,
                  size: 38,
                  color: AppColors.secondarySlate,
                ),
                SizedBox(height: 10),
                Text(
                  'Belum ada permintaan reset kata sandi pada filter ini.',
                  style: TextStyle(
                    fontWeight: FontWeight.w700,
                    color: AppColors.darkSlate,
                  ),
                ),
                SizedBox(height: 4),
                Text(
                  'Permintaan yang dikirim pengguna dari aplikasi mobile (Mahasiswa, Mitra UMKM, Peer Mentor) akan muncul di sini secara otomatis.',
                  textAlign: TextAlign.center,
                  style: TextStyle(
                    fontSize: 12.5,
                    color: AppColors.secondarySlate,
                  ),
                ),
              ],
            ),
          )
        else
          ..._items.map(_buildRequestCard),
      ],
    );
  }

  Widget _kpiTile(String label, String value, Color accent, Color bg) {
    return Container(
      width: 195,
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: const Color(0xFFE3EAF4)),
      ),
      child: Row(
        children: [
          Container(
            width: 38,
            height: 38,
            decoration: BoxDecoration(
              color: bg,
              borderRadius: BorderRadius.circular(10),
            ),
            child: Center(
              child: Text(
                value,
                style: TextStyle(
                  fontSize: 16,
                  fontWeight: FontWeight.w900,
                  color: accent,
                ),
              ),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              label,
              style: const TextStyle(
                fontSize: 12.5,
                fontWeight: FontWeight.w700,
                color: AppColors.darkSlate,
              ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _buildRequestCard(Map<String, dynamic> item) {
    final id = (item['id'] as num?)?.toInt() ?? 0;
    final userName = (item['user_name'] as String?) ?? 'Pengguna';
    final email = (item['email'] as String?) ?? '';
    final roleLabel = (item['role_label'] as String?) ?? 'Pengguna';
    final reason = (item['reason'] as String?)?.trim() ?? '';
    final status = (item['status'] as String?) ?? 'pending';
    final activeCode = (item['active_code'] as String?) ?? '';
    final remainingSec = (item['remaining_seconds'] as num?)?.toInt() ?? 0;
    final adminNotes = (item['admin_notes'] as String?)?.trim() ?? '';
    final busy = _busyRequestId == id;

    final (statusLabel, statusBg, statusFg) = switch (status) {
      'pending' => (
        'Menunggu Kode',
        const Color(0xFFFFFBEB),
        const Color(0xFFB45309),
      ),
      'code_issued' => (
        'Kode Aktif',
        AppColors.lightBlueSurface,
        AppColors.primaryNavy,
      ),
      'completed' => (
        'Selesai',
        const Color(0xFFECFDF5),
        const Color(0xFF047857),
      ),
      'rejected' => (
        'Ditolak',
        const Color(0xFFFEF2F2),
        const Color(0xFFB91C1C),
      ),
      _ => (
        'Kedaluwarsa',
        const Color(0xFFF1F5F9),
        const Color(0xFF475569),
      ),
    };

    return Container(
      width: double.infinity,
      margin: const EdgeInsets.only(bottom: 12),
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: const Color(0xFFE3EAF4)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Wrap(
            spacing: 8,
            runSpacing: 6,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              Text(
                userName,
                style: const TextStyle(
                  fontSize: 15,
                  fontWeight: FontWeight.w800,
                  color: AppColors.darkSlate,
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                decoration: BoxDecoration(
                  color: const Color(0xFFF1F5F9),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(
                  roleLabel,
                  style: const TextStyle(
                    fontSize: 11.5,
                    fontWeight: FontWeight.w700,
                    color: AppColors.darkSlate,
                  ),
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
                decoration: BoxDecoration(
                  color: statusBg,
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(
                  statusLabel,
                  style: TextStyle(
                    fontSize: 11.5,
                    fontWeight: FontWeight.w700,
                    color: statusFg,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 4),
          Text(
            email,
            style: const TextStyle(
              fontSize: 13,
              color: AppColors.secondarySlate,
            ),
          ),
          if (reason.isNotEmpty) ...[
            const SizedBox(height: 8),
            Text(
              'Catatan pengguna: "$reason"',
              style: const TextStyle(
                fontSize: 12.5,
                color: AppColors.darkSlate,
                fontStyle: FontStyle.italic,
              ),
            ),
          ],
          if (status == 'code_issued' && activeCode.isNotEmpty) ...[
            const SizedBox(height: 12),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
              decoration: BoxDecoration(
                color: AppColors.lightBlueSurface,
                borderRadius: BorderRadius.circular(12),
                border: Border.all(
                  color: AppColors.primaryNavy.withValues(alpha: 0.2),
                ),
              ),
              child: Wrap(
                spacing: 12,
                runSpacing: 8,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      const Icon(
                        Icons.pin_rounded,
                        size: 18,
                        color: AppColors.primaryNavy,
                      ),
                      const SizedBox(width: 8),
                      SelectableText(
                        activeCode,
                        style: const TextStyle(
                          fontSize: 18,
                          fontWeight: FontWeight.w900,
                          letterSpacing: 3,
                          color: AppColors.primaryNavy,
                        ),
                      ),
                    ],
                  ),
                  Text(
                    'Berlaku ~${(remainingSec / 60).ceil()} menit lagi',
                    style: const TextStyle(
                      fontSize: 12,
                      color: AppColors.secondarySlate,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  OutlinedButton.icon(
                    onPressed: () => _copyCode(activeCode),
                    icon: const Icon(Icons.copy_rounded, size: 15),
                    label: const Text('Salin Kode'),
                    style: OutlinedButton.styleFrom(
                      foregroundColor: AppColors.primaryNavy,
                      side: const BorderSide(color: AppColors.primaryNavy),
                      visualDensity: VisualDensity.compact,
                    ),
                  ),
                ],
              ),
            ),
          ],
          if (adminNotes.isNotEmpty) ...[
            const SizedBox(height: 8),
            Text(
              'Catatan admin: $adminNotes',
              style: const TextStyle(
                fontSize: 12,
                color: AppColors.secondarySlate,
              ),
            ),
          ],
          if (status == 'pending' ||
              status == 'code_issued' ||
              status == 'expired') ...[
            const SizedBox(height: 12),
            Wrap(
              spacing: 10,
              runSpacing: 8,
              children: [
                FilledButton.icon(
                  style: FilledButton.styleFrom(
                    backgroundColor: AppColors.primaryNavy,
                  ),
                  onPressed: busy ? null : () => _issueCode(item),
                  icon: busy
                      ? const SizedBox(
                          width: 14,
                          height: 14,
                          child: CircularProgressIndicator(
                            strokeWidth: 2,
                            color: Colors.white,
                          ),
                        )
                      : const Icon(Icons.vpn_key_rounded, size: 16),
                  label: Text(
                    status == 'code_issued'
                        ? 'Terbitkan Ulang Kode'
                        : 'Terbitkan Kode 6 Digit',
                  ),
                ),
                OutlinedButton.icon(
                  style: OutlinedButton.styleFrom(
                    foregroundColor: const Color(0xFFDC2626),
                    side: const BorderSide(color: Color(0xFFFCA5A5)),
                  ),
                  onPressed: busy ? null : () => _reject(item),
                  icon: const Icon(Icons.close_rounded, size: 16),
                  label: const Text('Tolak'),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }
}
