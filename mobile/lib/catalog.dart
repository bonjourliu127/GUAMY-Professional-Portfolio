import 'dart:convert';
import 'dart:io';

class Variant {
  final int id, stock;
  final String size, color;
  final double? price;
  const Variant(this.id, this.size, this.color, this.stock, [this.price]);

  factory Variant.fromJson(Map<String, dynamic> json) => Variant(
    _int(json['id']),
    '${json['size'] ?? ''}',
    '${json['color'] ?? ''}',
    _int(json['stock']),
    json['price_override'] == null ? null : _double(json['price_override']),
  );
}

int _int(dynamic value) => int.tryParse(value.toString()) ?? 0;
double _double(dynamic value) => double.tryParse(value.toString()) ?? 0;

List<String> _options(dynamic value, bool colors) {
  if (value is! List) return const [];
  final result = <String>[];
  for (final item in value) {
    final raw = item is Map ? (item['name'] ?? item['value'] ?? '') : item;
    if (raw is! String) continue;
    final label = raw.trim();
    if (label.isEmpty ||
        (colors && RegExp(r'^#[0-9a-fA-F]{6}$').hasMatch(label))) {
      continue;
    }
    if (!result.contains(label)) result.add(label);
  }
  return result;
}

class Product {
  final int id, stock;
  final String name, category, description, image;
  final double price;
  final List<Variant> variants;
  final List<String> sizes, colors;
  final bool hasVariants;
  bool get usesVariantStock => hasVariants || variants.isNotEmpty;
  const Product(
    this.id,
    this.name,
    this.category,
    this.description,
    this.price,
    this.image,
    this.stock, [
    this.variants = const [],
    this.sizes = const [],
    this.colors = const [],
    this.hasVariants = false,
  ]);

  factory Product.fromJson(Map<String, dynamic> json, Uri base) {
    final path = (json['image_url'] ?? '').toString();
    final image = path.isEmpty ? '' : base.resolve(path).toString();
    final variants = json['variants'];
    return Product(
      _int(json['id']),
      (json['product_name'] ?? 'GUAMY').toString(),
      (json['category'] ?? '').toString(),
      (json['description'] ?? '').toString(),
      _double(json['price']),
      image,
      _int(json['stock']),
      variants is List
          ? variants
                .whereType<Map<String, dynamic>>()
                .map(Variant.fromJson)
                .toList()
          : [],
      _options(json['sizes'], false),
      _options(json['colors'], true),
      json['has_variants'] == true,
    );
  }
}

class CatalogService {
  static const configuredBase = String.fromEnvironment('GUAMY_BASE_URL');
  static Uri get base {
    final address = configuredBase.isNotEmpty
        ? configuredBase
        : (Platform.isAndroid
              ? 'http://10.0.2.2:8888/GUAMY/'
              : 'http://localhost:8888/GUAMY/');
    return Uri.parse(address.endsWith('/') ? address : '$address/');
  }

  Future<List<Product>> fetch() async {
    final client = HttpClient()..connectionTimeout = const Duration(seconds: 8);
    try {
      final request = await client.getUrl(
        base.resolve('backend/api/products.php'),
      );
      final response = await request.close().timeout(
        const Duration(seconds: 12),
      );
      if (response.statusCode != 200) {
        throw const FormatException('API response');
      }
      final json = jsonDecode(
        await utf8.decoder.bind(response).join(),
      ) as Map<String, dynamic>;
      if (json['success'] != true || json['data'] is! List) {
        throw const FormatException('Catalog data');
      }
      return (json['data'] as List)
          .whereType<Map<String, dynamic>>()
          .map((item) => Product.fromJson(item, base))
          .toList();
    } finally {
      client.close(force: true);
    }
  }
}

const previewProducts = [
  Product(
    -1,
    '酒紅緞面洋裝',
    '洋裝',
    '細緻緞面與流暢線條，展現低調優雅。',
    2680,
    'assets/oxblood.png',
    0,
    [
      Variant(-11, 'S', '酒紅', 4),
      Variant(-12, 'M', '酒紅', 6),
      Variant(-13, 'S', '黑色', 3),
      Variant(-14, 'M', '黑色', 5),
    ],
  ),
  Product(
    -2,
    '絲質襯衫',
    '上衣',
    '柔和光澤搭配簡潔剪裁，適合日常穿搭。',
    1880,
    'assets/blouse.png',
    18,
  ),
];
