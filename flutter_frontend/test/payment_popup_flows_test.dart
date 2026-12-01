import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_frontend/core/network/api_exception.dart';
import 'package:flutter_frontend/features/mentor/data/mentor_api.dart';
import 'package:flutter_frontend/features/mentor/screens/mentor_featured_upgrade_screen.dart';
import 'package:flutter_frontend/features/msme/data/msme_api.dart';
import 'package:flutter_frontend/features/msme/screens/msme_upgrade_pro_screen.dart';
import 'package:flutter_frontend/features/msme/widgets/msme_finance_modals.dart';
import 'package:flutter_frontend/features/wallet/data/wallet_api.dart';
import 'package:flutter_frontend/features/wallet/screens/wallet_dashboard_screen.dart';
import 'package:flutter_test/flutter_test.dart';

class _FakeWalletApi extends WalletApi {
  _FakeWalletApi({this.topUpError});

  Object? topUpError;
  String? lastChannel;
  int? lastAmountTc;
  int _balanceTc = 120;

  @override
  Future<Map<String, dynamic>> summary() async => {
    'balance_tc': _balanceTc,
    'locked_balance_tc': 0,
    'estimated_idr': _balanceTc * 1000,
    'cashout_fee_percent': 0,
    'bank_accounts': const [],
    'recent_transactions': const [],
  };

  @override
  Future<Map<String, dynamic>> topUp({
    required int amountTc,
    String channel = 'qris_sandbox',
  }) async {
    lastAmountTc = amountTc;
    lastChannel = channel;
    if (topUpError != null) {
      throw topUpError!;
    }
    _balanceTc += amountTc;
    return {
      'id': 11,
      'amount_tc': amountTc,
      'amount_idr': amountTc * 1000,
      'payment_channel': channel,
      'payment_reference': 'TOP-TEST01',
      'balance_tc': _balanceTc,
    };
  }
}

class _FakeMentorApi extends MentorApi {
  _FakeMentorApi({this.premiumError});

  Object? premiumError;
  String? lastChannel;

  @override
  Future<Map<String, dynamic>> requestPremium({
    String paymentChannel = 'qris_sandbox',
  }) async {
    lastChannel = paymentChannel;
    if (premiumError != null) {
      throw premiumError!;
    }
    return {
      'id': 21,
      'amount_idr': 50000,
      'payment_status': 'paid',
      'payment_channel': paymentChannel,
      'payment_reference': 'TS-MP-TEST01',
      'is_premium': true,
    };
  }
}

class _FakeMsmeApi extends MsmeApi {
  _FakeMsmeApi({this.topUpError, this.subscribeError});

  Object? topUpError;
  Object? subscribeError;
  String? lastChannel;

  @override
  Future<Map<String, dynamic>> getSubscription() async => {
    'is_premium': false,
    'slots_used': 1,
    'slots_max': 2,
    'admin_fee_percent': 5,
    'monthly_quota_tc': 20,
    'active_subscription': null,
  };

  @override
  Future<Map<String, dynamic>> subscribePro({
    required String planType,
    String paymentChannel = 'qris_sandbox',
  }) async {
    lastChannel = paymentChannel;
    if (subscribeError != null) {
      throw subscribeError!;
    }
    return {
      'status': 'success',
      'message': 'Partner Pro aktif otomatis.',
      'data': {
        'is_premium': true,
        'monthly_quota_tc': 500,
        'active_subscription': {
          'id': 31,
          'plan_type': planType,
          'price_idr': planType == 'yearly' ? 490000 : 49000,
          'payment_channel': paymentChannel,
          'payment_reference': 'PRO-TEST01',
          'status': 'active',
          'expires_at': DateTime.now()
              .add(const Duration(days: 30))
              .toIso8601String(),
        },
      },
    };
  }

  @override
  Future<Map<String, dynamic>> topUp({
    required int amountTc,
    String paymentChannel = 'qris_sandbox',
  }) async {
    lastChannel = paymentChannel;
    if (topUpError != null) {
      throw topUpError!;
    }
    return {
      'status': 'success',
      'data': {
        'balance_tc': 300 + amountTc,
        'payment_reference': 'UMKM-TOP-01',
      },
    };
  }
}

void main() {
  setUp(() {
    FlutterSecureStorage.setMockInitialValues({});
  });

  Future<void> setCompactPhoneViewport(WidgetTester tester) async {
    tester.view.physicalSize = const Size(360, 740);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
  }

  group('Student Wallet Top-Up pop-ups', () {
    testWidgets('shows Pembayaran Berhasil pop-up with reference and channel', (
      tester,
    ) async {
      await setCompactPhoneViewport(tester);
      final api = _FakeWalletApi();
      await tester.pumpWidget(
        MaterialApp(home: WalletDashboardScreen(walletApi: api)),
      );
      await tester.pumpAndSettle();

      await tester.tap(find.text('Top-Up'));
      await tester.pumpAndSettle();

      await tester.tap(find.text('VA BCA'));
      await tester.pumpAndSettle();

      await tester.tap(find.text('Bayar & Proses Top-Up'));
      await tester.pumpAndSettle();

      expect(api.lastAmountTc, 100);
      expect(api.lastChannel, 'va_bca');
      expect(find.text('Pembayaran Berhasil'), findsOneWidget);
      expect(find.textContaining('TOP-TEST01'), findsOneWidget);
      expect(find.textContaining('VA BCA'), findsOneWidget);
    });

    testWidgets('shows Pembayaran Gagal pop-up when server rejects payment (402)', (
      tester,
    ) async {
      await setCompactPhoneViewport(tester);
      final api = _FakeWalletApi(
        topUpError: const ApiException(
          'Pembayaran belum terkonfirmasi masuk. Layanan hanya diproses otomatis setelah dana diterima.',
          statusCode: 402,
        ),
      );
      await tester.pumpWidget(
        MaterialApp(home: WalletDashboardScreen(walletApi: api)),
      );
      await tester.pumpAndSettle();

      await tester.tap(find.text('Top-Up'));
      await tester.pumpAndSettle();

      await tester.tap(find.text('Bayar & Proses Top-Up'));
      await tester.pumpAndSettle();

      expect(find.text('Pembayaran Gagal'), findsOneWidget);
      expect(
        find.textContaining('Pembayaran belum terkonfirmasi masuk'),
        findsOneWidget,
      );
      expect(find.text('Coba Lagi'), findsOneWidget);
    });

    testWidgets('shows Pembayaran Gagal pop-up when network fails', (
      tester,
    ) async {
      await setCompactPhoneViewport(tester);
      final api = _FakeWalletApi(topUpError: Exception('SocketException'));
      await tester.pumpWidget(
        MaterialApp(home: WalletDashboardScreen(walletApi: api)),
      );
      await tester.pumpAndSettle();

      await tester.tap(find.text('Top-Up'));
      await tester.pumpAndSettle();

      await tester.tap(find.text('Bayar & Proses Top-Up'));
      await tester.pumpAndSettle();

      expect(find.text('Pembayaran Gagal'), findsOneWidget);
      expect(find.textContaining('Koneksi bermasalah'), findsOneWidget);
    });

    testWidgets('shows Pembayaran Gagal pop-up for nominal below 10 TC', (
      tester,
    ) async {
      await setCompactPhoneViewport(tester);
      final api = _FakeWalletApi();
      await tester.pumpWidget(
        MaterialApp(home: WalletDashboardScreen(walletApi: api)),
      );
      await tester.pumpAndSettle();

      await tester.tap(find.text('Top-Up'));
      await tester.pumpAndSettle();

      await tester.enterText(find.byType(TextField), '5');
      await tester.pumpAndSettle();

      await tester.tap(find.text('Bayar & Proses Top-Up'));
      await tester.pumpAndSettle();

      expect(api.lastAmountTc, isNull);
      expect(find.text('Pembayaran Gagal'), findsOneWidget);
      expect(find.textContaining('Minimal top-up adalah 10 TC'), findsOneWidget);
    });
  });

  group('Peer Mentor Premium Upgrade pop-ups', () {
    testWidgets('shows Pembayaran Berhasil pop-up after channel confirmation', (
      tester,
    ) async {
      await setCompactPhoneViewport(tester);
      final api = _FakeMentorApi();
      await tester.pumpWidget(
        MaterialApp(home: MentorFeaturedUpgradeScreen(mentorApi: api)),
      );
      await tester.pumpAndSettle();

      final cta = find.text('Aktifkan Premium · Rp50.000 / bulan');
      await tester.scrollUntilVisible(
        cta,
        240,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();

      expect(
        find.text(
          'Premium aktif otomatis setelah pembayaran terverifikasi sistem.',
        ),
        findsOneWidget,
      );

      await tester.tap(cta);
      await tester.pumpAndSettle();

      await tester.tap(find.text('Virtual Account BCA'));
      await tester.pumpAndSettle();

      await tester.tap(find.text('Bayar Rp50.000 & Aktifkan Otomatis'));
      await tester.pumpAndSettle();

      expect(api.lastChannel, 'va_bca');
      expect(find.text('Pembayaran Berhasil'), findsOneWidget);
      expect(find.textContaining('TS-MP-TEST01'), findsOneWidget);
    });

    testWidgets('shows Pembayaran Gagal pop-up on HTTP 402 and network error', (
      tester,
    ) async {
      await setCompactPhoneViewport(tester);
      final api = _FakeMentorApi(
        premiumError: const ApiException(
          'Pembayaran belum terkonfirmasi masuk.',
          statusCode: 402,
        ),
      );
      await tester.pumpWidget(
        MaterialApp(home: MentorFeaturedUpgradeScreen(mentorApi: api)),
      );
      await tester.pumpAndSettle();

      final cta = find.text('Aktifkan Premium · Rp50.000 / bulan');
      await tester.scrollUntilVisible(
        cta,
        240,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(cta);
      await tester.pumpAndSettle();

      await tester.tap(find.text('Bayar Rp50.000 & Aktifkan Otomatis'));
      await tester.pumpAndSettle();

      expect(find.text('Pembayaran Gagal'), findsOneWidget);
      expect(
        find.textContaining('Pembayaran belum terkonfirmasi masuk'),
        findsOneWidget,
      );

      await tester.tap(find.text('Coba Lagi'));
      await tester.pumpAndSettle();

      // Switch to generic network failure to verify it does not crash uncaught
      api.premiumError = Exception('Network timeout');
      await tester.tap(cta);
      await tester.pumpAndSettle();
      await tester.tap(find.text('Bayar Rp50.000 & Aktifkan Otomatis'));
      await tester.pumpAndSettle();

      expect(find.text('Pembayaran Gagal'), findsOneWidget);
      expect(find.textContaining('Koneksi bermasalah'), findsOneWidget);
    });
  });

  group('MSME Partner Pro & Top-Up pop-ups', () {
    testWidgets('MSME Partner Pro shows Pembayaran Berhasil and Pembayaran Gagal', (
      tester,
    ) async {
      await setCompactPhoneViewport(tester);
      final api = _FakeMsmeApi(
        subscribeError: const ApiException(
          'Pembayaran gagal diverifikasi.',
          statusCode: 402,
        ),
      );
      await tester.pumpWidget(
        MaterialApp(home: MsmeUpgradeProScreen(msmeApi: api)),
      );
      await tester.pumpAndSettle();

      final cta = find.text('Berlangganan Rp49.000/bulan');
      await tester.tap(cta);
      await tester.pumpAndSettle();

      await tester.tap(find.textContaining('Aktifkan Pro'));
      await tester.pumpAndSettle();

      expect(find.text('Pembayaran Gagal'), findsOneWidget);
      expect(find.textContaining('Pembayaran gagal diverifikasi'), findsOneWidget);

      await tester.tap(find.text('Coba Lagi'));
      await tester.pumpAndSettle();

      api.subscribeError = null;
      await tester.tap(cta);
      await tester.pumpAndSettle();

      await tester.tap(find.textContaining('Aktifkan Pro'));
      await tester.pumpAndSettle();

      expect(find.text('Pembayaran Berhasil'), findsOneWidget);
      expect(find.textContaining('PRO-TEST01'), findsOneWidget);
    });

    testWidgets('MSME Top-Up sheet shows Pembayaran Gagal and Pembayaran Berhasil', (
      tester,
    ) async {
      await setCompactPhoneViewport(tester);
      final api = _FakeMsmeApi(
        topUpError: const ApiException(
          'Dana belum masuk ke rekening escrow.',
          statusCode: 402,
        ),
      );

      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: Builder(
              builder: (context) => ElevatedButton(
                onPressed: () {
                  MsmeTopUpSheet.show(
                    context,
                    msmeApi: api,
                    isPremium: false,
                  );
                },
                child: const Text('Buka Top-Up UMKM'),
              ),
            ),
          ),
        ),
      );

      await tester.tap(find.text('Buka Top-Up UMKM'));
      await tester.pumpAndSettle();

      final payBtn = find.textContaining('Bayar');
      await tester.ensureVisible(payBtn.last);
      await tester.tap(payBtn.last);
      await tester.pumpAndSettle();

      expect(find.text('Pembayaran Gagal'), findsOneWidget);
      expect(
        find.textContaining('Dana belum masuk ke rekening escrow'),
        findsOneWidget,
      );

      await tester.tap(find.text('Coba Lagi'));
      await tester.pumpAndSettle();

      api.topUpError = null;
      await tester.ensureVisible(payBtn.last);
      await tester.tap(payBtn.last);
      await tester.pumpAndSettle();

      expect(find.text('Pembayaran Berhasil'), findsOneWidget);
      expect(find.textContaining('UMKM-TOP-01'), findsOneWidget);
    });
  });
}
