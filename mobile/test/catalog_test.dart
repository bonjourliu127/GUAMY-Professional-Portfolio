import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/catalog.dart';

void main() {
  test('Keeps variant stock management when no active SKUs are returned', () {
    final product = Product.fromJson({
      'id': 1,
      'stock': 10,
      'has_variants': true,
      'variants': [],
    }, Uri.parse('http://localhost:8888/GUAMY/'));
    expect(product.usesVariantStock, isTrue);
    expect(product.variants, isEmpty);
  });

  test('Keeps legacy products without SKUs on product stock', () {
    final product = Product.fromJson({
      'id': 2,
      'stock': 10,
      'has_variants': false,
      'variants': [],
    }, Uri.parse('http://localhost:8888/GUAMY/'));
    expect(product.usesVariantStock, isFalse);
  });

  test('Reads legacy sizes and named colors without duplicate hex entries', () {
    final product = Product.fromJson({
      'id': 9,
      'price': 1681,
      'sizes': ['S', 'M'],
      'colors': ['白色', '#FFFFFF', '黑色', '#242424'],
    }, Uri.parse('http://localhost:8888/GUAMY/'));
    expect(product.sizes, ['S', 'M']);
    expect(product.colors, ['白色', '黑色']);
    expect(product.price, 1681);
  });

  test('Reads color objects and stock variants', () {
    final product = Product.fromJson({
      'id': 1,
      'colors': [
        {'name': '酒紅', 'value': '#641C32'},
      ],
      'variants': [
        {
          'id': 5,
          'size': 'S',
          'color': '酒紅',
          'stock': 3,
          'price_override': 1200,
        },
      ],
    }, Uri.parse('http://localhost:8888/GUAMY/'));
    expect(product.colors, ['酒紅']);
    expect(product.variants.single.id, 5);
    expect(product.variants.single.price, 1200);
  });
}
