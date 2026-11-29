import 'package:flutter_frontend/core/network/api_client.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  group('Pre-Hosting ApiClient.resolveMediaUrl', () {
    const railwayBase = 'https://talentsync-api.up.railway.app/api';

    test('resolves relative /storage paths against Railway HTTPS base URL', () {
      expect(
        ApiClient.resolveMediaUrl(
          '/storage/student-avatars/avatar.png',
          baseUrlOverride: railwayBase,
        ),
        'https://talentsync-api.up.railway.app/storage/student-avatars/avatar.png',
      );

      expect(
        ApiClient.resolveMediaUrl(
          'storage/umkm-logos/logo.jpg',
          baseUrlOverride: railwayBase,
        ),
        'https://talentsync-api.up.railway.app/storage/umkm-logos/logo.jpg',
      );
    });

    test('rewrites localhost, 127.0.0.1, and 10.0.2.2 URLs cleanly without leaking port 8000', () {
      expect(
        ApiClient.resolveMediaUrl(
          'http://localhost:8000/storage/mentor-cvs/cv.pdf',
          baseUrlOverride: railwayBase,
        ),
        'https://talentsync-api.up.railway.app/storage/mentor-cvs/cv.pdf',
      );

      expect(
        ApiClient.resolveMediaUrl(
          'http://127.0.0.1:8000/storage/student-ktms/ktm.png',
          baseUrlOverride: railwayBase,
        ),
        'https://talentsync-api.up.railway.app/storage/student-ktms/ktm.png',
      );

      expect(
        ApiClient.resolveMediaUrl(
          'http://10.0.2.2:8000/storage/voucher-designs/v1.png',
          baseUrlOverride: railwayBase,
        ),
        'https://talentsync-api.up.railway.app/storage/voucher-designs/v1.png',
      );
    });

    test('preserves external HTTPS URLs, avatar tokens, and handles empty inputs', () {
      expect(
        ApiClient.resolveMediaUrl(
          'https://images.unsplash.com/photo-12345',
          baseUrlOverride: railwayBase,
        ),
        'https://images.unsplash.com/photo-12345',
      );
      expect(
        ApiClient.resolveMediaUrl('avatar:preset_1', baseUrlOverride: railwayBase),
        'avatar:preset_1',
      );
      expect(ApiClient.resolveMediaUrl(null, baseUrlOverride: railwayBase), isNull);
      expect(ApiClient.resolveMediaUrl('   ', baseUrlOverride: railwayBase), isNull);
    });

    test('keeps custom non-default port when targeting staging/emulator server', () {
      expect(
        ApiClient.resolveMediaUrl(
          'http://localhost:8000/storage/a.png',
          baseUrlOverride: 'http://10.0.2.2:8000/api',
        ),
        'http://10.0.2.2:8000/storage/a.png',
      );
    });
  });
}
