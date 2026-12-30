import 'dart:convert';
import 'dart:io';

import 'package:material_ui/material_ui.dart';

import 'catalog.dart';

class OrderResult {
  final String number;
  final double total;
  const OrderResult(this.number, this.total);
}

class OrderRejected implements Exception {
  final String message;
  const OrderRejected(this.message);
}

class OrderService {
  Future<OrderResult> submit(Map<String, dynamic> order) async {
    final client = HttpClient()
      ..connectionTimeout = const Duration(seconds: 10);
    try {
      final request = await client.postUrl(
        CatalogService.base.resolve('backend/api/orders.php'),
      );
      request.headers.contentType = ContentType.json;
      final bytes = utf8.encode(jsonEncode(order));
      request.contentLength = bytes.length;
      request.add(bytes);
      final response = await request.close().timeout(
        const Duration(seconds: 30),
      );
      final body = await utf8.decoder
          .bind(response)
          .join()
          .timeout(const Duration(seconds: 15));
      final json = jsonDecode(body) as Map<String, dynamic>;
      if (response.statusCode >= 400 &&
          response.statusCode < 500 &&
          json['success'] == false) {
        throw OrderRejected(json['message']?.toString() ?? '訂單建立失敗');
      }
      if (response.statusCode != 201 || json['success'] != true) {
        throw const FormatException('Order response');
      }
      final data = json['data'] as Map<String, dynamic>;
      final number = data['order_number'] as String;
      final total = double.parse(data['total_amount'].toString());
      if (number.isEmpty) throw const FormatException('Order number');
      return OrderResult(number, total);
    } finally {
      client.close(force: true);
    }
  }
}

class CheckoutPage extends StatefulWidget {
  final List<Map<String, dynamic>> items;
  final String totalLabel;
  final VoidCallback onOrdered;
  final OrderService? service;
  const CheckoutPage({
    super.key,
    required this.items,
    required this.totalLabel,
    required this.onOrdered,
    this.service,
  });

  @override
  State<CheckoutPage> createState() => _CheckoutPageState();
}

class _CheckoutPageState extends State<CheckoutPage> {
  final form = GlobalKey<FormState>();
  String name = '', phone = '', email = '', address = '', note = '';
  String shipping = 'home';
  bool submitting = false, uncertain = false;
  OrderResult? result;
  String? error;

  Future<void> submit() async {
    if (submitting || !form.currentState!.validate()) return;
    form.currentState!.save();
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('確認送出訂單'),
        content: Text(
          uncertain
              ? '上次送出結果尚未確認。請先至網站查詢是否已成立訂單，避免重複下單。確認沒有訂單後才繼續。'
              : '預估合計 ${widget.totalLabel}，付款方式為貨到付款。確定送出？',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('取消'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: Text(uncertain ? '已確認未成立' : '確認送出'),
          ),
        ],
      ),
    );
    if (!mounted || confirmed != true) return;
    setState(() {
      submitting = true;
      error = null;
    });
    try {
      final order = await (widget.service ?? OrderService()).submit({
        'name': name,
        'phone': phone,
        'email': email,
        'address': address,
        'shipping_method': shipping,
        'payment_method': 'cod',
        'note': note,
        'items': widget.items,
      });
      if (!mounted) return;
      widget.onOrdered();
      setState(() {
        result = order;
        uncertain = false;
      });
    } on OrderRejected catch (e) {
      if (mounted) {
        setState(() {
          error = e.message;
          uncertain = false;
        });
      }
    } catch (_) {
      if (mounted) {
        setState(() {
          uncertain = true;
          error = '無法確認訂單是否成立。請先查詢訂單，再決定是否重送。';
        });
      }
    } finally {
      if (mounted) setState(() => submitting = false);
    }
  }

  Widget field(
    String label,
    String value,
    ValueChanged<String> save, {
    bool requiredField = true,
    TextInputType? keyboard,
    String? Function(String?)? validate,
    int lines = 1,
  }) => Padding(
    padding: const EdgeInsets.only(bottom: 14),
    child: TextFormField(
      initialValue: value,
      keyboardType: keyboard,
      maxLines: lines,
      enabled: !submitting,
      decoration: InputDecoration(
        labelText: label,
        border: const OutlineInputBorder(),
      ),
      validator: (v) {
        if (requiredField && (v ?? '').trim().isEmpty) return '請填寫$label';
        return validate?.call(v);
      },
      onSaved: (v) => save((v ?? '').trim()),
    ),
  );

  @override
  Widget build(BuildContext context) {
    final order = result;
    return PopScope(
      canPop: !submitting,
      child: Scaffold(
        appBar: AppBar(title: const Text('收件與結帳')),
        body: order != null
            ? Center(
                child: SingleChildScrollView(
                  padding: const EdgeInsets.all(24),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      const Icon(Icons.check_circle_outline, size: 56),
                      const SizedBox(height: 16),
                      const Text(
                        '訂單建立成功',
                        style: TextStyle(
                          fontSize: 24,
                          fontWeight: FontWeight.bold,
                        ),
                      ),
                      const SizedBox(height: 12),
                      SelectableText('訂單編號：${order.number}'),
                      Text(
                        '訂單金額：NT\$ ${order.total.toStringAsFixed(order.total == order.total.roundToDouble() ? 0 : 2)}',
                      ),
                      const Text('付款方式：貨到付款'),
                      const SizedBox(height: 24),
                      FilledButton(
                        onPressed: () => Navigator.pop(context),
                        child: const Text('返回購物袋'),
                      ),
                    ],
                  ),
                ),
              )
            : Form(
                key: form,
                child: SingleChildScrollView(
                  padding: const EdgeInsets.all(20),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text(
                        '預估合計  ${widget.totalLabel}',
                        style: Theme.of(context).textTheme.titleLarge,
                      ),
                      const SizedBox(height: 20),
                      field('收件姓名', name, (v) => name = v),
                      field(
                        '電話',
                        phone,
                        (v) => phone = v,
                        keyboard: TextInputType.phone,
                        validate: (v) =>
                            RegExp(r'^[0-9+\-\s]{8,20}$')
                                .hasMatch((v ?? '').trim())
                            ? null
                            : '請輸入有效電話',
                      ),
                      field(
                        'Email（選填）',
                        email,
                        (v) => email = v,
                        requiredField: false,
                        keyboard: TextInputType.emailAddress,
                        validate: (v) =>
                            (v ?? '').trim().isEmpty ||
                                RegExp(r'^[^\s@]+@[^\s@]+\.[^\s@]+$')
                                    .hasMatch(v!.trim())
                            ? null
                            : 'Email 格式錯誤',
                      ),
                      DropdownButtonFormField<String>(
                        initialValue: shipping,
                        decoration: const InputDecoration(
                          labelText: '配送方式',
                          border: OutlineInputBorder(),
                        ),
                        items: const [
                          DropdownMenuItem(value: 'home', child: Text('宅配')),
                          DropdownMenuItem(value: 'store', child: Text('超商取貨')),
                        ],
                        onChanged: submitting
                            ? null
                            : (v) => setState(() => shipping = v ?? 'home'),
                      ),
                      const SizedBox(height: 14),
                      field(
                        shipping == 'home' ? '收件地址' : '超商門市名稱與地址',
                        address,
                        (v) => address = v,
                      ),
                      field(
                        '訂單備註（選填）',
                        note,
                        (v) => note = v,
                        requiredField: false,
                        lines: 3,
                      ),
                      const Text('付款方式　貨到付款'),
                      const SizedBox(height: 12),
                      if (error != null) ...[
                        Text(
                          error!,
                          style: TextStyle(
                            color: Theme.of(context).colorScheme.error,
                          ),
                        ),
                        const SizedBox(height: 12),
                      ],
                      FilledButton(
                        onPressed: submitting ? null : submit,
                        child: submitting
                            ? const SizedBox(
                                width: 20,
                                height: 20,
                                child: CircularProgressIndicator(
                                  strokeWidth: 2,
                                ),
                              )
                            : const Text('確認訂單'),
                      ),
                    ],
                  ),
                ),
              ),
      ),
    );
  }
}
