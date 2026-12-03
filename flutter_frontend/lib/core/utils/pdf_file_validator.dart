import 'dart:typed_data';

/// Strict PDF validation helper shared across all document upload pickers
/// (CV, KTM, certificates, deliverables, and chat attachments).
class PdfFileValidator {
  const PdfFileValidator._();

  static const List<String> allowedExtensions = ['pdf'];

  static bool isPdfFileName(String name) {
    final trimmed = name.trim().toLowerCase();
    return trimmed.endsWith('.pdf');
  }

  static bool hasPdfSignature(Uint8List bytes) {
    if (bytes.length < 4) return false;
    final limit = bytes.length < 1024 ? bytes.length - 3 : 1021;
    for (var i = 0; i <= limit; i++) {
      if (bytes[i] == 0x25 && // %
          bytes[i + 1] == 0x50 && // P
          bytes[i + 2] == 0x44 && // D
          bytes[i + 3] == 0x46) { // F
        return true;
      }
    }
    return false;
  }

  /// Returns an Indonesian error message if invalid, or `null` when valid.
  static String? validate({
    required String fileName,
    required Uint8List bytes,
    required int maxBytes,
    required String documentLabel,
  }) {
    if (!isPdfFileName(fileName) || !hasPdfSignature(bytes)) {
      return '$documentLabel wajib berformat PDF (.pdf). Format Word, CSV, gambar, atau lainnya tidak didukung.';
    }
    if (bytes.lengthInBytes > maxBytes) {
      final mb = (maxBytes / (1024 * 1024)).round();
      return 'Ukuran $documentLabel maksimal $mb MB.';
    }
    return null;
  }
}
