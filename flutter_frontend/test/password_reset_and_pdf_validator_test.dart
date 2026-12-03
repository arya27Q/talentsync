import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_frontend/core/utils/pdf_file_validator.dart';
import 'package:flutter_frontend/features/auth/widgets/forgot_password_sheet.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  group('PdfFileValidator', () {
    final validPdfBytes = Uint8List.fromList([0x25, 0x50, 0x44, 0x46, 0x2D, 0x31, 0x2E, 0x34]); // %PDF-1.4
    final fakeBytes = Uint8List.fromList([0x50, 0x4B, 0x03, 0x04, 0x14, 0x00]); // ZIP/DOCX header

    test('accepts valid PDF within size limit', () {
      final err = PdfFileValidator.validate(
        fileName: 'cv_mahasiswa.pdf',
        bytes: validPdfBytes,
        maxBytes: 5 * 1024 * 1024,
        documentLabel: 'Dokumen CV',
      );
      expect(err, isNull);
    });

    test('rejects docx, csv, jpg, and spoofed .pdf without %PDF signature', () {
      for (final name in ['cv.docx', 'data.csv', 'ktm.jpg', 'ktm.png', 'spoof.pdf']) {
        final err = PdfFileValidator.validate(
          fileName: name,
          bytes: fakeBytes,
          maxBytes: 5 * 1024 * 1024,
          documentLabel: 'Dokumen KTM',
        );
        expect(err, isNotNull);
        expect(err, contains('PDF'));
      }
    });

    test('rejects oversized PDF', () {
      final err = PdfFileValidator.validate(
        fileName: 'big.pdf',
        bytes: validPdfBytes,
        maxBytes: 4,
        documentLabel: 'Dokumen CV',
      );
      expect(err, isNotNull);
      expect(err, contains('maksimal'));
    });
  });

  testWidgets('ForgotPasswordSheet renders both tabs cleanly on 360dp phone without overflow', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(360, 740);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(
          body: ForgotPasswordSheet(
            role: 'mentor',
            roleLabel: 'Peer Mentor',
            initialIdentifier: 'mentor@talentsync.id',
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('Reset Kata Sandi Peer Mentor'), findsOneWidget);
    expect(find.text('1. Ajukan Reset'), findsOneWidget);
    expect(find.text('2. Masukkan Kode'), findsOneWidget);
    expect(find.text('Kirim Permintaan ke Admin'), findsOneWidget);

    // Switch to step 2
    await tester.tap(find.text('2. Masukkan Kode'));
    await tester.pumpAndSettle();

    expect(find.text('Kode Reset 6 Digit dari Admin'), findsOneWidget);
    expect(find.text('Simpan Kata Sandi Baru'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
