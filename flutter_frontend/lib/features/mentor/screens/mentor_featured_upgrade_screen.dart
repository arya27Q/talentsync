import 'package:flutter/material.dart';
import 'package:flutter_frontend/core/constants/app_colors.dart';
import 'package:flutter_frontend/core/network/api_exception.dart';
import 'package:flutter_frontend/core/widgets/app_status_dialog.dart';
import 'package:flutter_frontend/features/mentor/data/mentor_api.dart';
import 'package:flutter_frontend/features/mentor/widgets/mentor_ui.dart';

class MentorFeaturedUpgradeArgs {
  const MentorFeaturedUpgradeArgs({required this.balanceTc, this.onSelectTab});

  final int balanceTc;
  final ValueChanged<int>? onSelectTab;
}

class MentorFeaturedUpgradeScreen extends StatefulWidget {
  const MentorFeaturedUpgradeScreen({
    super.key,
    this.balanceTc = 420,
    this.onSelectTab,
    this.mentorApi,
  });

  final int balanceTc;
  final ValueChanged<int>? onSelectTab;
  final MentorApi? mentorApi;

  @override
  State<MentorFeaturedUpgradeScreen> createState() =>
      _MentorFeaturedUpgradeScreenState();
}

class _MentorFeaturedUpgradeScreenState
    extends State<MentorFeaturedUpgradeScreen> {
  static const _channels = [
    (id: 'qris_sandbox', label: 'QRIS Instan', icon: Icons.qr_code_2_rounded),
    (id: 'va_bca', label: 'Virtual Account BCA', icon: Icons.account_balance_rounded),
    (id: 'va_mandiri', label: 'Virtual Account Mandiri', icon: Icons.account_balance_rounded),
    (id: 'gopay', label: 'GoPay', icon: Icons.account_balance_wallet_rounded),
  ];

  late final MentorApi _mentorApi = widget.mentorApi ?? MentorApi.instance;
  bool _submitting = false;

  int get _estimatedSaving => (widget.balanceTc * 1000 * .10).round();

  Future<({String id, String label})?> _pickPaymentChannel() async {
    String selected = 'qris_sandbox';
    return showModalBottomSheet<({String id, String label})>(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setModalState) => SafeArea(
          child: SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(20, 14, 20, 20),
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
                      borderRadius: BorderRadius.circular(2),
                    ),
                  ),
                ),
                const SizedBox(height: 16),
                const Text(
                  'Konfirmasi Langganan Mentor Premium',
                  style: TextStyle(
                    fontSize: 17,
                    fontWeight: FontWeight.w800,
                    color: AppColors.darkSlate,
                  ),
                ),
                const SizedBox(height: 4),
                const Text(
                  'Paket Bulanan (30 Hari) · Total Rp50.000',
                  style: TextStyle(
                    fontSize: 13,
                    fontWeight: FontWeight.w600,
                    color: AppColors.primaryNavy,
                  ),
                ),
                const SizedBox(height: 16),
                const Text(
                  'Pilih Metode Pembayaran',
                  style: TextStyle(
                    fontSize: 13,
                    fontWeight: FontWeight.w700,
                    color: AppColors.darkSlate,
                  ),
                ),
                const SizedBox(height: 10),
                ..._channels.map((ch) {
                  final isPicked = selected == ch.id;
                  return Padding(
                    padding: const EdgeInsets.only(bottom: 8),
                    child: InkWell(
                      onTap: () => setModalState(() => selected = ch.id),
                      borderRadius: BorderRadius.circular(14),
                      child: Container(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 14,
                          vertical: 12,
                        ),
                        decoration: BoxDecoration(
                          color: isPicked
                              ? const Color(0xFFEFF6FF)
                              : AppColors.canvasWhite,
                          borderRadius: BorderRadius.circular(14),
                          border: Border.all(
                            color: isPicked
                                ? AppColors.primaryNavy
                                : AppColors.borderSlate,
                            width: isPicked ? 1.5 : 1,
                          ),
                        ),
                        child: Row(
                          children: [
                            Icon(
                              ch.icon,
                              size: 20,
                              color: isPicked
                                  ? AppColors.primaryNavy
                                  : AppColors.secondarySlate,
                            ),
                            const SizedBox(width: 12),
                            Expanded(
                              child: Text(
                                ch.label,
                                style: TextStyle(
                                  fontSize: 13.5,
                                  fontWeight: FontWeight.w700,
                                  color: isPicked
                                      ? AppColors.primaryNavy
                                      : AppColors.darkSlate,
                                ),
                              ),
                            ),
                            Icon(
                              isPicked
                                  ? Icons.radio_button_checked_rounded
                                  : Icons.radio_button_off_rounded,
                              size: 20,
                              color: isPicked
                                  ? AppColors.primaryNavy
                                  : AppColors.secondarySlate,
                            ),
                          ],
                        ),
                      ),
                    ),
                  );
                }),
                const SizedBox(height: 12),
                SizedBox(
                  width: double.infinity,
                  height: 50,
                  child: ElevatedButton(
                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.primaryNavy,
                      foregroundColor: Colors.white,
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(14),
                      ),
                    ),
                    onPressed: () {
                      final picked = _channels.firstWhere(
                        (c) => c.id == selected,
                        orElse: () => _channels.first,
                      );
                      Navigator.pop(ctx, (id: picked.id, label: picked.label));
                    },
                    child: const Text(
                      'Bayar Rp50.000 & Aktifkan Otomatis',
                      style: TextStyle(fontWeight: FontWeight.w800),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  Future<void> _requestPremium() async {
    if (_submitting) return;
    final pickedChannel = await _pickPaymentChannel();
    if (pickedChannel == null || !mounted) return;

    setState(() => _submitting = true);
    try {
      final result = await _mentorApi.requestPremium(
        paymentChannel: pickedChannel.id,
      );
      if (!mounted) return;
      setState(() => _submitting = false);
      final amountIdr = (result['amount_idr'] as num?)?.toInt() ?? 50000;
      final reference = (result['payment_reference'] as String?) ?? '';
      await AppStatusDialog.showSuccess(
        context,
        title: 'Pembayaran Berhasil',
        message:
            'Paket Mentor Premium ${_rupiah(amountIdr)} via ${pickedChannel.label} telah terverifikasi otomatis${reference.isNotEmpty ? ' · Ref: $reference' : ''}. Potongan pencairan Anda kini 0% selama 30 hari.',
      );
      if (mounted) Navigator.pop(context, true);
    } on ApiException catch (error) {
      if (!mounted) return;
      setState(() => _submitting = false);
      await AppStatusDialog.showError(
        context,
        title: 'Pembayaran Gagal',
        message: error.message,
        buttonText: 'Coba Lagi',
      );
    } catch (_) {
      if (!mounted) return;
      setState(() => _submitting = false);
      await AppStatusDialog.showError(
        context,
        title: 'Pembayaran Gagal',
        message:
            'Koneksi bermasalah saat memverifikasi pembayaran. Dana tidak terpotong, silakan coba lagi.',
        buttonText: 'Mengerti',
      );
    } finally {
      if (mounted && _submitting) setState(() => _submitting = false);
    }
  }

  String _rupiah(int amount) {
    final digits = amount.toString();
    final result = StringBuffer();
    for (var i = 0; i < digits.length; i++) {
      if (i > 0 && (digits.length - i) % 3 == 0) result.write('.');
      result.write(digits[i]);
    }
    return 'Rp$result';
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    backgroundColor: AppColors.canvasWhite,
    body: SafeArea(
      bottom: false,
      child: Column(
        children: [
          // Header matching screenshot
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
                const Expanded(
                  child: Text(
                    'Upgrade Premium',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(
                      color: AppColors.darkSlate,
                      fontSize: 20,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
              ],
            ),
          ),

          // Scrollable content with bottom padding 120
          Expanded(
            child: ListView(
              padding: const EdgeInsets.fromLTRB(20, 6, 20, 120),
              children: [
                // 1. Hero Banner Card matching Screenshot 3
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.all(22),
                  decoration: BoxDecoration(
                    color: AppColors.primaryNavy,
                    borderRadius: BorderRadius.circular(26),
                    boxShadow: [
                      BoxShadow(
                        color: AppColors.primaryNavy.withValues(alpha: 0.3),
                        blurRadius: 16,
                        offset: const Offset(0, 6),
                      ),
                    ],
                  ),
                  child: Stack(
                    children: [
                      // Abstract circular overlay
                      Positioned(
                        right: -30,
                        top: -30,
                        child: Container(
                          width: 130,
                          height: 130,
                          decoration: BoxDecoration(
                            shape: BoxShape.circle,
                            border: Border.all(
                              color: Colors.white.withValues(alpha: 0.12),
                              width: 22,
                            ),
                          ),
                        ),
                      ),
                      Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Container(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 12,
                              vertical: 6,
                            ),
                            decoration: BoxDecoration(
                              color: AppColors.accentAmberGold,
                              borderRadius: BorderRadius.circular(10),
                            ),
                            child: Row(
                              mainAxisSize: MainAxisSize.min,
                              children: const [
                                Icon(
                                  Icons.workspace_premium_rounded,
                                  color: AppColors.darkSlate,
                                  size: 16,
                                ),
                                SizedBox(width: 6),
                                Flexible(
                                  child: Text(
                                    'Featured Mentor',
                                    maxLines: 1,
                                    overflow: TextOverflow.ellipsis,
                                    style: TextStyle(
                                      color: AppColors.darkSlate,
                                      fontWeight: FontWeight.w800,
                                      fontSize: 12,
                                    ),
                                  ),
                                ),
                              ],
                            ),
                          ),
                          const SizedBox(height: 18),
                          const Text(
                            'Cairkan semua TimeCoin\ntanpa potongan.',
                            style: TextStyle(
                              color: Colors.white,
                              fontSize: 22,
                              fontWeight: FontWeight.w800,
                              height: 1.25,
                            ),
                          ),
                          const SizedBox(height: 10),
                          const Text(
                            'Rp50.000 / bulan · batalkan kapan saja',
                            style: TextStyle(
                              color: Colors.white70,
                              fontSize: 13,
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 14),

                // 2. Benefits List Card matching Screenshot 3
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.symmetric(horizontal: 16),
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
                  child: Column(
                    children: const [
                      _BenefitItem(
                        icon: Icons.money_off_csred_rounded,
                        title: '0% biaya admin cash-out',
                        detail: 'Paket gratis dipotong 10% setiap cash-out TimeCoin',
                      ),
                      Divider(height: 1, color: AppColors.borderSlate),
                      _BenefitItem(
                        icon: Icons.trending_up_rounded,
                        title: 'Top search visibility',
                        detail:
                            'Tampil di urutan teratas Cari Mentor mahasiswa',
                      ),
                      Divider(height: 1, color: AppColors.borderSlate),
                      _BenefitItem(
                        icon: Icons.workspace_premium_rounded,
                        title: 'Badge Featured Mentor',
                        detail: 'Tanda kepercayaan di profil dan kartu mentor',
                      ),
                      Divider(height: 1, color: AppColors.borderSlate),
                      _BenefitItem(
                        icon: Icons.thumb_up_alt_rounded,
                        title: 'Prioritas permintaan UMKM',
                        detail:
                            'Rekomendasimu tampil pertama di profil pelamar',
                      ),
                      Divider(height: 1, color: AppColors.borderSlate),
                      _BenefitItem(
                        icon: Icons.all_inclusive_rounded,
                        title: 'Layanan tanpa batas',
                        detail: 'Paket gratis maksimal 3 layanan aktif',
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 14),

                // 3. Calculator Card matching Screenshot 4
                Container(
                  width: double.infinity,
                  padding: const EdgeInsets.all(18),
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
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'Hitung penghematanmu',
                        style: TextStyle(
                          color: AppColors.darkSlate,
                          fontSize: 15.5,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        'Saldo saat ini ${widget.balanceTc} TC (Rp${widget.balanceTc * 1000})',
                        style: const TextStyle(
                          color: AppColors.secondarySlate,
                          fontSize: 12,
                        ),
                      ),
                      const SizedBox(height: 14),

                      // Two Comparison Boxes Row
                      Row(
                        children: [
                          Expanded(
                            child: Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 12,
                                vertical: 12,
                              ),
                              decoration: BoxDecoration(
                                color: const Color(0xFFFEF2F2),
                                borderRadius: BorderRadius.circular(14),
                              ),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.center,
                                children: [
                                  const Text(
                                    'Admin paket gratis',
                                    style: TextStyle(
                                      color: Color(0xFF64748B),
                                      fontSize: 11.5,
                                      fontWeight: FontWeight.w600,
                                    ),
                                  ),
                                  const SizedBox(height: 4),
                                  Text(
                                    _rupiah(_estimatedSaving),
                                    style: const TextStyle(
                                      color: Color(0xFFDC2626),
                                      fontWeight: FontWeight.w800,
                                      fontSize: 17,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Container(
                              padding: const EdgeInsets.symmetric(
                                horizontal: 12,
                                vertical: 12,
                              ),
                              decoration: BoxDecoration(
                                color: const Color(0xFFECFDF5),
                                borderRadius: BorderRadius.circular(14),
                              ),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.center,
                                children: const [
                                  Text(
                                    'Admin Featured',
                                    style: TextStyle(
                                      color: Color(0xFF64748B),
                                      fontSize: 11.5,
                                      fontWeight: FontWeight.w600,
                                    ),
                                  ),
                                  SizedBox(height: 4),
                                  Text(
                                    'Rp0',
                                    style: TextStyle(
                                      color: Color(0xFF059669),
                                      fontWeight: FontWeight.w800,
                                      fontSize: 17,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      const Text(
                        'Premium aktif otomatis setelah pembayaran terverifikasi sistem.',
                        style: TextStyle(
                          color: AppColors.primaryNavy,
                          fontWeight: FontWeight.w700,
                          fontSize: 12.5,
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 14),
                SizedBox(
                  width: double.infinity,
                  height: 52,
                  child: FilledButton(
                    onPressed: _submitting ? null : _requestPremium,
                    style: FilledButton.styleFrom(
                      backgroundColor: AppColors.primaryNavy,
                    ),
                    child: _submitting
                        ? const SizedBox(
                            width: 20,
                            height: 20,
                            child: CircularProgressIndicator(
                              strokeWidth: 2,
                              color: Colors.white,
                            ),
                          )
                        : const Text('Aktifkan Premium · Rp50.000 / bulan'),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    ),
    bottomNavigationBar: MentorBottomNav(
      selectedIndex: 4,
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

class _BenefitItem extends StatelessWidget {
  const _BenefitItem({
    required this.icon,
    required this.title,
    required this.detail,
  });

  final IconData icon;
  final String title;
  final String detail;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 14),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Container(
          width: 42,
          height: 42,
          decoration: BoxDecoration(
            color: const Color(0xFFFFF7ED),
            borderRadius: BorderRadius.circular(14),
          ),
          alignment: Alignment.center,
          child: Icon(icon, color: const Color(0xFFC2410C), size: 21),
        ),
        const SizedBox(width: 12),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                title,
                style: const TextStyle(
                  color: AppColors.darkSlate,
                  fontWeight: FontWeight.w800,
                  fontSize: 14,
                ),
              ),
              const SizedBox(height: 3),
              Text(
                detail,
                style: const TextStyle(
                  color: AppColors.secondarySlate,
                  fontSize: 12,
                  height: 1.4,
                ),
              ),
            ],
          ),
        ),
      ],
    ),
  );
}
