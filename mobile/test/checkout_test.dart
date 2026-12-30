import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:mobile/checkout.dart';

class FakeOrders extends OrderService {
  Map<String, dynamic>? sent;
  @override
  Future<OrderResult> submit(Map<String, dynamic> order) async {
    sent = order;
    return const OrderResult('GU-TEST', 1681);
  }
}

void main() {
  testWidgets('Confirms checkout and clears bag after success', (tester) async {
    final service = FakeOrders();
    var ordered = false;
    await tester.pumpWidget(
      MaterialApp(
        home: CheckoutPage(
          items: const [
            {'productId': 9, 'quantity': 1, 'size': 'S', 'color': '白色'},
          ],
          totalLabel: 'NT\$ 1,681',
          service: service,
          onOrdered: () => ordered = true,
        ),
      ),
    );
    final fields = find.byType(TextFormField);
    await tester.enterText(fields.at(0), '測試收件人');
    await tester.enterText(fields.at(1), '0912345678');
    await tester.enterText(fields.at(3), '台北市測試路 1 號');
    await tester.ensureVisible(find.text('確認訂單'));
    await tester.tap(find.text('確認訂單'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('確認送出'));
    await tester.pumpAndSettle();
    expect(find.text('訂單建立成功'), findsOneWidget);
    expect(service.sent?['shipping_method'], 'home');
    expect(service.sent?['name'], '測試收件人');
    expect(ordered, isTrue);
  });
}
