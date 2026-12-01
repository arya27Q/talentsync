import 'package:flutter_frontend/core/widgets/brand_logo.dart';
import 'package:flutter_frontend/main.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  testWidgets('App smoke test - boots correctly with official brand logo', (
    WidgetTester tester,
  ) async {
    await tester.pumpWidget(const MyApp());
    expect(find.byType(BrandLogo), findsOneWidget);
    expect(find.text('Mahasiswa, UMKM, dan Mentor'), findsOneWidget);
  });
}
