import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/main.dart';

void main() {
  testWidgets('Store navigation shows the shopping bag', (tester) async {
    await tester.pumpWidget(const GuamyApp());
    await tester.tap(find.text('購物袋'));
    await tester.pump();
    expect(find.text('購物袋目前沒有商品'), findsOneWidget);
  });
}
