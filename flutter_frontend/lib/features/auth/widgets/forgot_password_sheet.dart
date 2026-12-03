import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_frontend/core/constants/app_colors.dart';
import 'package:flutter_frontend/core/network/api_exception.dart';
import 'package:flutter_frontend/core/widgets/app_status_dialog.dart';
import 'package:flutter_frontend/features/auth/data/auth_api.dart';

class ForgotPasswordSheet extends StatefulWidget {
  const ForgotPasswordSheet({
    super.key,
    required this.role,
    required this.roleLabel,
    this.initialIdentifier = '',
    this.authApi,
  });

  final String role;
  final String roleLabel;
  final String initialIdentifier;
  final AuthApi? authApi;

  static Future<void> show(
    BuildContext context, {
    required String role,
    required String roleLabel,
    String initialIdentifier = '',
    AuthApi? authApi,
  }) {
    return showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.transparent,
      builder: (_) => ForgotPasswordSheet(
        role: role,
        roleLabel: roleLabel,
        initialIdentifier: initialIdentifier,
        authApi: authApi,
      ),
    );
  }

  @override
  State<ForgotPasswordSheet> createState() => _ForgotPasswordSheetState();
}

class _ForgotPasswordSheetState extends State<ForgotPasswordSheet> {
  late final AuthApi _authApi = widget.authApi ?? AuthApi();
  late final TextEditingController _identifierCtrl = TextEditingController(
    text: widget.initialIdentifier,
  );
  final TextEditingController _reasonCtrl = TextEditingController();
  final TextEditingController _codeCtrl = TextEditingController();
  final TextEditingController _newPasswordCtrl = TextEditingController();
  final TextEditingController _confirmPasswordCtrl = TextEditingController();

  int _tabIndex = 0; // 0 = Ajukan Reset, 1 = Masukkan Kode
  bool _submitting = false;
  bool _obscurePassword = true;
  bool _obscureConfirm = true;
  String? _errorMessage;
  String? _requestSuccessMessage;

  @override
  void dispose() {
    _identifierCtrl.dispose();
    _reasonCtrl.dispose();
    _codeCtrl.dispose();
    _newPasswordCtrl.dispose();
    _confirmPasswordCtrl.dispose();
    super.dispose();
  }

  String get _identifierLabel => widget.role == 'student'
      ? 'Email atau NIM Terdaftar'
      : 'Email Akun Terdaftar';

  String get _identifierHint => widget.role == 'student'
      ? 'Contoh: 24051214017 atau nama@mhs.unesa.ac.id'
      : 'Contoh: akun@talentsync.id';

  Future<void> _submitResetRequest() async {
    final identifier = _identifierCtrl.text.trim();
    if (identifier.isEmpty) {
      setState(() => _errorMessage = 'Masukkan $_identifierLabel terlebih dahulu.');
      return;
    }

    setState(() {
      _submitting = true;
      _errorMessage = null;
      _requestSuccessMessage = null;
    });

    try {
      final res = await _authApi.requestPasswordReset(
        identifier: identifier,
        role: widget.role,
        reason: _reasonCtrl.text.trim(),
      );
      if (!mounted) return;
      final message = (res['message'] as String?) ??
          'Permintaan reset sandi telah dikirim ke Admin TalentSync.';
      setState(() {
        _requestSuccessMessage = message;
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _errorMessage = e.message);
    } catch (_) {
      if (!mounted) return;
      setState(
        () => _errorMessage =
            'Tidak dapat terhubung ke server. Periksa koneksi internet Anda.',
      );
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  Future<void> _confirmResetCode() async {
    final identifier = _identifierCtrl.text.trim();
    final code = _codeCtrl.text.trim();
    final password = _newPasswordCtrl.text;
    final confirm = _confirmPasswordCtrl.text;

    if (identifier.isEmpty) {
      setState(() => _errorMessage = 'Masukkan $_identifierLabel terlebih dahulu.');
      return;
    }
    if (code.length != 6) {
      setState(() => _errorMessage = 'Kode reset dari Admin harus 6 angka.');
      return;
    }
    if (password.length < 8) {
      setState(() => _errorMessage = 'Kata sandi baru minimal 8 karakter.');
      return;
    }
    if (password != confirm) {
      setState(() => _errorMessage = 'Konfirmasi kata sandi baru tidak cocok.');
      return;
    }

    setState(() {
      _submitting = true;
      _errorMessage = null;
    });

    try {
      final successMessage = await _authApi.confirmPasswordReset(
        identifier: identifier,
        role: widget.role,
        code: code,
        password: password,
        passwordConfirmation: confirm,
      );
      if (!mounted) return;
      Navigator.pop(context);
      await AppStatusDialog.showSuccess(
        context,
        title: 'Kata Sandi Diperbarui',
        message: successMessage,
        buttonText: 'Masuk Sekarang',
      );
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _errorMessage = e.message);
    } catch (_) {
      if (!mounted) return;
      setState(
        () => _errorMessage =
            'Gagal memproses kode reset. Periksa koneksi internet Anda.',
      );
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final bottomInset = MediaQuery.viewInsetsOf(context).bottom;

    return Container(
      decoration: const BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      padding: EdgeInsets.fromLTRB(20, 12, 20, 20 + bottomInset),
      child: SafeArea(
        top: false,
        child: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Center(
                child: Container(
                  width: 40,
                  height: 4,
                  decoration: BoxDecoration(
                    color: AppColors.borderSlate,
                    borderRadius: BorderRadius.circular(99),
                  ),
                ),
              ),
              const SizedBox(height: 16),
              Row(
                children: [
                  Container(
                    width: 42,
                    height: 42,
                    decoration: BoxDecoration(
                      color: AppColors.lightBlueSurface,
                      borderRadius: BorderRadius.circular(12),
                    ),
                    child: const Icon(
                      Icons.lock_reset_rounded,
                      color: AppColors.primaryNavy,
                      size: 22,
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'Reset Kata Sandi ${widget.roleLabel}',
                          style: const TextStyle(
                            fontSize: 16,
                            fontWeight: FontWeight.w800,
                            color: AppColors.darkSlate,
                          ),
                        ),
                        const SizedBox(height: 2),
                        const Text(
                          'Verifikasi melalui kode 6 digit dari Admin TalentSync',
                          style: TextStyle(
                            fontSize: 12,
                            color: AppColors.secondarySlate,
                          ),
                        ),
                      ],
                    ),
                  ),
                  IconButton(
                    onPressed: _submitting ? null : () => Navigator.pop(context),
                    icon: const Icon(
                      Icons.close_rounded,
                      color: AppColors.secondarySlate,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 16),

              // Two-step segmented switcher
              Container(
                padding: const EdgeInsets.all(4),
                decoration: BoxDecoration(
                  color: AppColors.canvasWhite,
                  borderRadius: BorderRadius.circular(14),
                  border: Border.all(color: AppColors.borderSlate),
                ),
                child: Row(
                  children: [
                    _buildStepTab(0, '1. Ajukan Reset'),
                    const SizedBox(width: 4),
                    _buildStepTab(1, '2. Masukkan Kode'),
                  ],
                ),
              ),
              const SizedBox(height: 16),

              if (_errorMessage != null) ...[
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: const Color(0xFFFEF2F2),
                    borderRadius: BorderRadius.circular(12),
                    border: Border.all(color: const Color(0xFFFECACA)),
                  ),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Icon(
                        Icons.error_outline_rounded,
                        color: Color(0xFFDC2626),
                        size: 18,
                      ),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          _errorMessage!,
                          style: const TextStyle(
                            fontSize: 12.5,
                            color: Color(0xFF991B1B),
                            fontWeight: FontWeight.w500,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 14),
              ],

              _buildFieldLabel(_identifierLabel),
              const SizedBox(height: 6),
              TextField(
                controller: _identifierCtrl,
                enabled: !_submitting,
                keyboardType: TextInputType.emailAddress,
                decoration: _inputDecoration(
                  hint: _identifierHint,
                  icon: Icons.person_outline_rounded,
                ),
              ),
              const SizedBox(height: 14),

              if (_tabIndex == 0) ...[
                _buildFieldLabel('Catatan Singkat (Opsional)'),
                const SizedBox(height: 6),
                TextField(
                  controller: _reasonCtrl,
                  enabled: !_submitting,
                  maxLength: 150,
                  maxLines: 2,
                  decoration: _inputDecoration(
                    hint: 'Contoh: Lupa kata sandi setelah ganti perangkat',
                    icon: Icons.notes_rounded,
                  ),
                ),
                const SizedBox(height: 8),
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: AppColors.canvasWhite,
                    borderRadius: BorderRadius.circular(12),
                    border: Border.all(color: AppColors.borderSlate),
                  ),
                  child: const Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Icon(
                        Icons.info_outline_rounded,
                        color: AppColors.primaryNavy,
                        size: 18,
                      ),
                      SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          'Permintaan Anda akan tampil di Portal Admin TalentSync. Setelah Admin menerbitkan kode 6 digit, masukkan kode tersebut pada tab "2. Masukkan Kode".',
                          style: TextStyle(
                            fontSize: 12,
                            color: AppColors.secondarySlate,
                            height: 1.4,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
                if (_requestSuccessMessage != null) ...[
                  const SizedBox(height: 14),
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.all(14),
                    decoration: BoxDecoration(
                      color: const Color(0xFFECFDF5),
                      borderRadius: BorderRadius.circular(14),
                      border: Border.all(color: const Color(0xFFA7F3D0)),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            const Icon(
                              Icons.check_circle_rounded,
                              color: Color(0xFF059669),
                              size: 18,
                            ),
                            const SizedBox(width: 8),
                            Expanded(
                              child: Text(
                                _requestSuccessMessage!,
                                style: const TextStyle(
                                  fontSize: 12.5,
                                  color: Color(0xFF065F46),
                                  fontWeight: FontWeight.w600,
                                  height: 1.4,
                                ),
                              ),
                            ),
                          ],
                        ),
                        const SizedBox(height: 10),
                        SizedBox(
                          width: double.infinity,
                          child: OutlinedButton.icon(
                            onPressed: () {
                              setState(() {
                                _tabIndex = 1;
                                _errorMessage = null;
                              });
                            },
                            icon: const Icon(
                              Icons.arrow_forward_rounded,
                              size: 16,
                            ),
                            label: const Text('Sudah Dapat Kode? Masukkan Kode'),
                            style: OutlinedButton.styleFrom(
                              foregroundColor: const Color(0xFF065F46),
                              side: const BorderSide(color: Color(0xFF34D399)),
                              shape: RoundedRectangleBorder(
                                borderRadius: BorderRadius.circular(12),
                              ),
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),
                ],
                const SizedBox(height: 16),
                SizedBox(
                  width: double.infinity,
                  height: 50,
                  child: FilledButton(
                    onPressed: _submitting ? null : _submitResetRequest,
                    style: FilledButton.styleFrom(
                      backgroundColor: AppColors.primaryNavy,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(14),
                      ),
                    ),
                    child: _submitting
                        ? const SizedBox(
                            width: 20,
                            height: 20,
                            child: CircularProgressIndicator(
                              strokeWidth: 2.2,
                              color: Colors.white,
                            ),
                          )
                        : const Text(
                            'Kirim Permintaan ke Admin',
                            style: TextStyle(
                              fontWeight: FontWeight.bold,
                              fontSize: 14,
                            ),
                          ),
                  ),
                ),
              ] else ...[
                _buildFieldLabel('Kode Reset 6 Digit dari Admin'),
                const SizedBox(height: 6),
                TextField(
                  controller: _codeCtrl,
                  enabled: !_submitting,
                  keyboardType: TextInputType.number,
                  maxLength: 6,
                  inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                  style: const TextStyle(
                    fontSize: 18,
                    fontWeight: FontWeight.w800,
                    letterSpacing: 6,
                    color: AppColors.darkSlate,
                  ),
                  decoration: _inputDecoration(
                    hint: '000000',
                    icon: Icons.pin_rounded,
                  ),
                ),
                const SizedBox(height: 10),
                _buildFieldLabel('Kata Sandi Baru (Minimal 8 Karakter)'),
                const SizedBox(height: 6),
                TextField(
                  controller: _newPasswordCtrl,
                  enabled: !_submitting,
                  obscureText: _obscurePassword,
                  decoration: _inputDecoration(
                    hint: 'Masukkan kata sandi baru',
                    icon: Icons.lock_outline_rounded,
                    suffix: IconButton(
                      onPressed: () =>
                          setState(() => _obscurePassword = !_obscurePassword),
                      icon: Icon(
                        _obscurePassword
                            ? Icons.visibility_off_rounded
                            : Icons.visibility_rounded,
                        size: 20,
                        color: AppColors.secondarySlate,
                      ),
                    ),
                  ),
                ),
                const SizedBox(height: 12),
                _buildFieldLabel('Konfirmasi Kata Sandi Baru'),
                const SizedBox(height: 6),
                TextField(
                  controller: _confirmPasswordCtrl,
                  enabled: !_submitting,
                  obscureText: _obscureConfirm,
                  decoration: _inputDecoration(
                    hint: 'Ulangi kata sandi baru',
                    icon: Icons.lock_outline_rounded,
                    suffix: IconButton(
                      onPressed: () =>
                          setState(() => _obscureConfirm = !_obscureConfirm),
                      icon: Icon(
                        _obscureConfirm
                            ? Icons.visibility_off_rounded
                            : Icons.visibility_rounded,
                        size: 20,
                        color: AppColors.secondarySlate,
                      ),
                    ),
                  ),
                ),
                const SizedBox(height: 18),
                SizedBox(
                  width: double.infinity,
                  height: 50,
                  child: FilledButton(
                    onPressed: _submitting ? null : _confirmResetCode,
                    style: FilledButton.styleFrom(
                      backgroundColor: AppColors.primaryNavy,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(14),
                      ),
                    ),
                    child: _submitting
                        ? const SizedBox(
                            width: 20,
                            height: 20,
                            child: CircularProgressIndicator(
                              strokeWidth: 2.2,
                              color: Colors.white,
                            ),
                          )
                        : const Text(
                            'Simpan Kata Sandi Baru',
                            style: TextStyle(
                              fontWeight: FontWeight.bold,
                              fontSize: 14,
                            ),
                          ),
                  ),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildStepTab(int index, String label) {
    final active = _tabIndex == index;
    return Expanded(
      child: InkWell(
        borderRadius: BorderRadius.circular(10),
        onTap: _submitting
            ? null
            : () {
                setState(() {
                  _tabIndex = index;
                  _errorMessage = null;
                });
              },
        child: Container(
          padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 8),
          decoration: BoxDecoration(
            color: active ? AppColors.primaryNavy : Colors.transparent,
            borderRadius: BorderRadius.circular(10),
          ),
          child: Center(
            child: Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(
                fontSize: 12.5,
                fontWeight: FontWeight.w700,
                color: active ? Colors.white : AppColors.secondarySlate,
              ),
            ),
          ),
        ),
      ),
    );
  }

  Widget _buildFieldLabel(String text) => Text(
    text,
    style: const TextStyle(
      fontSize: 12.5,
      fontWeight: FontWeight.w700,
      color: AppColors.darkSlate,
    ),
  );

  InputDecoration _inputDecoration({
    required String hint,
    required IconData icon,
    Widget? suffix,
  }) {
    return InputDecoration(
      hintText: hint,
      hintStyle: const TextStyle(
        fontSize: 13,
        color: AppColors.secondarySlate,
        letterSpacing: 0,
        fontWeight: FontWeight.normal,
      ),
      prefixIcon: Icon(icon, size: 20, color: AppColors.secondarySlate),
      suffixIcon: suffix,
      filled: true,
      fillColor: AppColors.canvasWhite,
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
      border: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: const BorderSide(color: AppColors.borderSlate),
      ),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: const BorderSide(color: AppColors.borderSlate),
      ),
      focusedBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: const BorderSide(color: AppColors.primaryNavy, width: 1.5),
      ),
    );
  }
}
