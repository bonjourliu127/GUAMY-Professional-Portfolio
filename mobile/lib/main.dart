import 'package:material_ui/material_ui.dart';

import 'catalog.dart';
import 'checkout.dart';

const wine = Color(0xff641c32);
const cream = Color(0xfffaf7f1);
const gold = Color(0xffa48045);

void main() => runApp(const GuamyApp());

class GuamyApp extends StatelessWidget {
  const GuamyApp({super.key});

  @override
  Widget build(BuildContext context) => MaterialApp(
    title: 'GUAMY',
    debugShowCheckedModeBanner: false,
    theme: ThemeData(
      colorScheme: ColorScheme.fromSeed(seedColor: wine, surface: cream),
      scaffoldBackgroundColor: cream,
      useMaterial3: true,
    ),
    home: const StorePage(),
  );
}

class BagLine {
  final Product product;
  final Variant? variant;
  final String? size, color;
  int quantity;
  BagLine(this.product, this.variant, this.quantity, this.size, this.color);
  double get price => variant?.price ?? product.price;
  int get limit => (variant?.stock ?? product.stock).clamp(0, 99);
}

String money(double price) {
  final value = price.toStringAsFixed(price == price.roundToDouble() ? 0 : 2);
  final parts = value.split('.');
  final whole = parts.first.replaceAllMapped(
    RegExp(r'\B(?=(\d{3})+(?!\d))'),
    (_) => ',',
  );
  return 'NT\$ ' + whole + (parts.length > 1 ? '.${parts.last}' : '');
}

class ProductImage extends StatelessWidget {
  final String source;
  final BoxFit fit;
  const ProductImage(this.source, {super.key, this.fit = BoxFit.cover});
  @override
  Widget build(BuildContext context) {
    Widget placeholder() => const ColoredBox(
      color: Color(0xffe9e1d7),
      child: Center(child: Icon(Icons.checkroom, color: gold, size: 36)),
    );
    if (source.startsWith('assets/')) {
      return Image.asset(
        source,
        fit: fit,
        errorBuilder: (_, __, ___) => placeholder(),
      );
    }
    if (source.startsWith('http://') || source.startsWith('https://')) {
      return Image.network(
        source,
        fit: fit,
        errorBuilder: (_, __, ___) => placeholder(),
      );
    }
    return placeholder();
  }
}

class StorePage extends StatefulWidget {
  const StorePage({super.key});
  @override
  State<StorePage> createState() => _StorePageState();
}

class _StorePageState extends State<StorePage> {
  List<Product> products = [];
  final List<BagLine> bag = [];
  bool loading = true, preview = false;
  bool refreshFailed = false;
  int tab = 0;
  String category = '全部', query = '';

  int reserved(int productId, int? variantId) => bag
      .where(
        (line) => line.product.id == productId && line.variant?.id == variantId,
      )
      .fold(0, (sum, line) => sum + line.quantity);

  @override
  void initState() {
    super.initState();
    load();
  }

  Future<void> load() async {
    setState(() => loading = true);
    try {
      final result = await CatalogService().fetch();
      if (!mounted) return;
      setState(() {
        if (preview) bag.removeWhere((line) => line.product.id < 0);
        products = result;
        preview = false;
        refreshFailed = false;
        category = '全部';
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        if (products.isEmpty || preview) {
          products = previewProducts;
          preview = true;
          category = '全部';
        } else {
          refreshFailed = true;
        }
      });
    } finally {
      if (mounted) setState(() => loading = false);
    }
  }

  void add(Product product, Variant? variant, String size, String color) {
    if (product.usesVariantStock && variant == null) return;
    final limit = variant?.stock ?? product.stock;
    if (limit < 1) return;
    final existing = bag
        .where(
          (line) =>
              line.product.id == product.id &&
              line.variant?.id == variant?.id &&
              line.size == size &&
              line.color == color,
        )
        .firstOrNull;
    if (reserved(product.id, variant?.id) >= limit ||
        (existing?.quantity ?? 0) >= 99) {
      ScaffoldMessenger.of(context)
          .showSnackBar(const SnackBar(content: Text('已達可加入數量上限')));
      return;
    }
    setState(() {
      if (existing == null) {
        bag.add(BagLine(product, variant, 1, size, color));
      } else {
        existing.quantity++;
      }
    });
    ScaffoldMessenger.of(context)
        .showSnackBar(const SnackBar(content: Text('已加入購物袋')));
  }

  Future<void> details(Product product) async {
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => ProductPage(
          product: product,
          onAdd: (variant, size, color) => add(product, variant, size, color),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final count = bag.fold<int>(0, (sum, line) => sum + line.quantity);
    return Scaffold(
      body: SafeArea(child: tab == 0 ? catalogView() : bagView()),
      bottomNavigationBar: NavigationBar(
        selectedIndex: tab,
        onDestinationSelected: (index) => setState(() => tab = index),
        destinations: [
          const NavigationDestination(
            icon: Icon(Icons.grid_view_outlined),
            selectedIcon: Icon(Icons.grid_view),
            label: '商品',
          ),
          NavigationDestination(
            icon: Badge(
              isLabelVisible: count > 0,
              label: Text('$count'),
              child: const Icon(Icons.shopping_bag_outlined),
            ),
            label: '購物袋',
          ),
        ],
      ),
    );
  }

  Widget catalogView() {
    final categories = [
      '全部',
      ...products.map((p) => p.category).where((c) => c.isNotEmpty).toSet(),
    ];
    final visible = products
        .where(
          (p) =>
              (category == '全部' || p.category == category) &&
              ('${p.name} ${p.category}').toLowerCase().contains(
                query.trim().toLowerCase(),
              ),
        )
        .toList();
    return Column(
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(20, 14, 20, 8),
          child: Row(
            children: [
              const Text(
                'GUAMY',
                style: TextStyle(
                  fontFamily: 'Georgia',
                  fontSize: 32,
                  fontWeight: FontWeight.bold,
                  letterSpacing: 3,
                  color: wine,
                ),
              ),
              const Spacer(),
              IconButton(
                onPressed: loading ? null : load,
                tooltip: '重新整理',
                icon: const Icon(Icons.refresh),
              ),
            ],
          ),
        ),
        const Padding(
          padding: EdgeInsets.symmetric(horizontal: 20),
          child: Align(
            alignment: Alignment.centerLeft,
            child: Text(
              'WOMEN’S COLLECTION',
              style: TextStyle(
                color: gold,
                letterSpacing: 2,
                fontSize: 11,
                fontWeight: FontWeight.w600,
              ),
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 10),
          child: TextField(
            onChanged: (value) => setState(() => query = value),
            decoration: InputDecoration(
              hintText: '搜尋商品',
              prefixIcon: const Icon(Icons.search),
              filled: true,
              fillColor: Colors.white,
              border: OutlineInputBorder(
                borderRadius: BorderRadius.circular(14),
                borderSide: BorderSide.none,
              ),
            ),
          ),
        ),
        SizedBox(
          height: 48,
          child: ListView.separated(
            padding: const EdgeInsets.symmetric(horizontal: 20),
            scrollDirection: Axis.horizontal,
            itemCount: categories.length,
            separatorBuilder: (_, __) => const SizedBox(width: 8),
            itemBuilder: (_, i) => ChoiceChip(
              label: Text(categories[i]),
              selected: category == categories[i],
              onSelected: (_) => setState(() => category = categories[i]),
            ),
          ),
        ),
        if (preview)
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 4, 20, 8),
            child: Row(
              children: [
                const Expanded(
                  child: Text('目前顯示離線示範商品', style: TextStyle(color: wine)),
                ),
                TextButton(
                  onPressed: loading ? null : load,
                  child: const Text('重試'),
                ),
              ],
            ),
          ),
        if (refreshFailed)
          const Padding(
            padding: EdgeInsets.symmetric(horizontal: 20, vertical: 8),
            child: Text('更新失敗，目前顯示上次載入的商品。', style: TextStyle(color: wine)),
          ),
        Expanded(
          child: loading
              ? const Center(child: CircularProgressIndicator())
              : visible.isEmpty
              ? const Center(child: Text('沒有符合條件的商品'))
              : LayoutBuilder(
                  builder: (context, constraints) => GridView.builder(
                    padding: const EdgeInsets.fromLTRB(20, 10, 20, 24),
                    gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
                      crossAxisCount: constraints.maxWidth > 650 ? 3 : 2,
                      crossAxisSpacing: 12,
                      mainAxisSpacing: 16,
                      childAspectRatio: .62,
                    ),
                    itemCount: visible.length,
                    itemBuilder: (_, i) {
                      final p = visible[i];
                      return InkWell(
                        onTap: () => details(p),
                        borderRadius: BorderRadius.circular(14),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Expanded(
                              child: ClipRRect(
                                borderRadius: BorderRadius.circular(14),
                                child: SizedBox.expand(
                                  child: ProductImage(p.image),
                                ),
                              ),
                            ),
                            const SizedBox(height: 8),
                            Text(
                              p.category,
                              style: const TextStyle(color: gold, fontSize: 12),
                            ),
                            Text(
                              p.name,
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: const TextStyle(
                                fontWeight: FontWeight.w600,
                                fontSize: 15,
                              ),
                            ),
                            Text(
                              money(p.price),
                              style: const TextStyle(color: wine),
                            ),
                          ],
                        ),
                      );
                    },
                  ),
                ),
        ),
      ],
    );
  }

  Widget bagView() {
    final subtotal = bag.fold<double>(
      0,
      (sum, line) => sum + line.price * line.quantity,
    );
    final shipping = subtotal == 0 || subtotal >= 1000 ? 0.0 : 100.0;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const Padding(
          padding: EdgeInsets.all(20),
          child: Text(
            '購物袋',
            style: TextStyle(
              color: wine,
              fontSize: 28,
              fontWeight: FontWeight.bold,
            ),
          ),
        ),
        Expanded(
          child: bag.isEmpty
              ? const Center(child: Text('購物袋目前沒有商品'))
              : ListView.builder(
                  padding: const EdgeInsets.symmetric(horizontal: 20),
                  itemCount: bag.length,
                  itemBuilder: (_, i) {
                    final line = bag[i];
                    return Padding(
                      padding: const EdgeInsets.only(bottom: 16),
                      child: Row(
                        children: [
                          ClipRRect(
                            borderRadius: BorderRadius.circular(10),
                            child: SizedBox(
                              width: 72,
                              height: 96,
                              child: ProductImage(line.product.image),
                            ),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  line.product.name,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.bold,
                                  ),
                                ),
                                if ((line.size ?? '').isNotEmpty ||
                                    (line.color ?? '').isNotEmpty)
                                  Text(
                                    [line.size, line.color]
                                        .whereType<String>()
                                        .where((s) => s.isNotEmpty)
                                        .join(' / '),
                                  ),
                                Text(
                                  money(line.price),
                                  style: const TextStyle(color: wine),
                                ),
                                Row(
                                  children: [
                                    IconButton(
                                      onPressed: () => setState(() {
                                        if (line.quantity == 1) {
                                          bag.remove(line);
                                        } else {
                                          line.quantity--;
                                        }
                                      }),
                                      icon: const Icon(
                                        Icons.remove_circle_outline,
                                      ),
                                    ),
                                    Text('${line.quantity}'),
                                    IconButton(
                                      onPressed:
                                          reserved(
                                                    line.product.id,
                                                    line.variant?.id,
                                                  ) >=
                                                  line.limit ||
                                              line.quantity >= 99
                                          ? null
                                          : () =>
                                                setState(() => line.quantity++),
                                      icon: const Icon(
                                        Icons.add_circle_outline,
                                      ),
                                    ),
                                  ],
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                    );
                  },
                ),
        ),
        if (bag.isNotEmpty)
          Padding(
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Divider(),
                Text('商品小計  ' + money(subtotal)),
                Text('運費  ' + money(shipping)),
                Text(
                  '合計  ' + money(subtotal + shipping),
                  style: const TextStyle(
                    fontSize: 20,
                    fontWeight: FontWeight.bold,
                    color: wine,
                  ),
                ),
                const SizedBox(height: 8),
                SizedBox(
                  width: double.infinity,
                  child: FilledButton(
                    onPressed:
                        bag.any(
                          (line) =>
                              line.product.id <= 0 ||
                              line.size == null ||
                              line.color == null,
                        )
                        ? null
                        : () {
                            final items = bag
                                .map(
                                  (line) => <String, dynamic>{
                                    'productId': line.product.id,
                                    'variantId': line.variant?.id,
                                    'quantity': line.quantity,
                                    'size': line.size,
                                    'color': line.color,
                                  },
                                )
                                .toList();
                            Navigator.of(context).push(
                              MaterialPageRoute<void>(
                                builder: (_) => CheckoutPage(
                                  items: items,
                                  totalLabel: money(subtotal + shipping),
                                  onOrdered: () {
                                    if (mounted) setState(() => bag.clear());
                                  },
                                ),
                              ),
                            );
                          },
                    child: const Text('前往結帳'),
                  ),
                ),
                if (bag.any((line) => line.product.id <= 0))
                  const Text('離線示範商品無法結帳，請連線後選購。'),
                if (bag.any((line) => line.size == null || line.color == null))
                  const Text('購物袋含舊版商品資料，請移除後重新選購。'),
              ],
            ),
          ),
      ],
    );
  }
}

class ProductPage extends StatefulWidget {
  final Product product;
  final void Function(Variant?, String, String) onAdd;
  const ProductPage({super.key, required this.product, required this.onAdd});
  @override
  State<ProductPage> createState() => _ProductPageState();
}

class _ProductPageState extends State<ProductPage> {
  Variant? selected;
  String? size, color;
  @override
  void initState() {
    super.initState();
    selected = widget.product.variants.where((v) => v.stock > 0).firstOrNull;
  }

  @override
  Widget build(BuildContext context) {
    final p = widget.product;
    final available =
        (selected?.stock ?? (p.usesVariantStock ? 0 : p.stock)) > 0 &&
        (p.usesVariantStock ||
            ((p.sizes.isEmpty || size != null) &&
                (p.colors.isEmpty || color != null)));
    return Scaffold(
      appBar: AppBar(title: const Text('商品詳情'), backgroundColor: cream),
      body: ListView(
        children: [
          AspectRatio(aspectRatio: 4 / 5, child: ProductImage(p.image)),
          Padding(
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  p.category,
                  style: const TextStyle(color: gold, letterSpacing: 2),
                ),
                const SizedBox(height: 6),
                Text(
                  p.name,
                  style: const TextStyle(
                    fontSize: 26,
                    fontWeight: FontWeight.bold,
                    color: wine,
                  ),
                ),
                const SizedBox(height: 8),
                Text(
                  money(selected?.price ?? p.price),
                  style: const TextStyle(fontSize: 20, color: wine),
                ),
                const SizedBox(height: 12),
                Text(p.description),
                if (p.variants.isNotEmpty) ...[
                  const SizedBox(height: 20),
                  const Text(
                    '選擇尺寸與顏色',
                    style: TextStyle(fontWeight: FontWeight.bold),
                  ),
                  Wrap(
                    spacing: 8,
                    children: p.variants
                        .map(
                          (v) => ChoiceChip(
                            label: Text('${v.size} / ${v.color}'),
                            selected: selected?.id == v.id,
                            onSelected: v.stock > 0
                                ? (_) => setState(() => selected = v)
                                : null,
                          ),
                        )
                        .toList(),
                  ),
                ],
                if (!p.usesVariantStock && p.sizes.isNotEmpty) ...[
                  const SizedBox(height: 16),
                  const Text('選擇尺寸'),
                  Wrap(
                    spacing: 8,
                    children: p.sizes
                        .map(
                          (s) => ChoiceChip(
                            label: Text(s),
                            selected: size == s,
                            onSelected: (_) => setState(() => size = s),
                          ),
                        )
                        .toList(),
                  ),
                ],
                if (!p.usesVariantStock && p.colors.isNotEmpty) ...[
                  const SizedBox(height: 16),
                  const Text('選擇顏色'),
                  Wrap(
                    spacing: 8,
                    children: p.colors
                        .map(
                          (c) => ChoiceChip(
                            label: Text(c),
                            selected: color == c,
                            onSelected: (_) => setState(() => color = c),
                          ),
                        )
                        .toList(),
                  ),
                ],
              ],
            ),
          ),
        ],
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: FilledButton(
            onPressed: available
                ? () => widget.onAdd(
                    selected,
                    selected?.size ?? size ?? '',
                    selected?.color ?? color ?? '',
                  )
                : null,
            child: Text(
              available
                  ? '加入購物袋'
                  : (p.usesVariantStock && selected == null ||
                            !p.usesVariantStock && p.stock <= 0
                        ? '暫無庫存'
                        : '請選擇尺寸與顏色'),
            ),
          ),
        ),
      ),
    );
  }
}
