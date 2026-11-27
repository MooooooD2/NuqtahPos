<?php

namespace App\Http\Controllers;

use App\Contracts\Repositories\ProductRepositoryInterface;
use App\Http\Requests\AddStockRequest;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Requests\UploadProductImageRequest;
use App\Http\Resources\ProductResource;
use App\Models\Medicine;
use App\Models\Product;
use App\Services\BarcodeLookupService;
use App\Services\DynamicPricingService;
use App\Services\ImageUploadService;
use App\Services\StockService;
use App\Traits\ApiResponse;
use App\Traits\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * @group Products
 */
class ProductController extends Controller
{
    use ApiResponse;
    use AuditLog;

    public function __construct(
        private StockService $stockService,
        private ProductRepositoryInterface $productRepo,
        private DynamicPricingService $pricing,
        private ImageUploadService $imageUpload,
        private BarcodeLookupService $barcodeLookup,
    ) {}

    public function index()
    {
        return view('warehouse.index');
    }

    public function all(Request $request)
    {
        $request->validate([
            'search' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'low_stock' => 'nullable|in:0,1,true,false',
            'per_page' => 'nullable|integer|min:10|max:200',
            'all' => 'nullable|in:0,1,true,false',
        ]);

        $filters = $request->only(['search', 'category', 'low_stock', 'per_page']);
        $fetchAll = $request->boolean('all');

        $products = $this->productRepo->all($filters, $fetchAll);

        // Phase 9: Attach dynamic pricing data to each product
        $happyHourActive = $this->pricing->isHappyHourActive();
        $productsWithPricing = ProductResource::collection($products)->toArray($request);
        if ($happyHourActive || $request->boolean('with_pricing')) {
            foreach ($productsWithPricing as &$p) {
                $priceData = $this->pricing->getEffectivePrice($p['id'], 1, $request->integer('customer_group_id') ?: null);
                $p['effective_price'] = $priceData['price'];
                $p['discount_pct'] = $priceData['discount_pct'];
                $p['price_rule'] = $priceData['rule'];
                $p['has_discount'] = $priceData['has_discount'];
            }
        }

        return $this->success([
            'products' => $productsWithPricing,
            'happy_hour_active' => $happyHourActive,
        ]);
    }

    public function store(StoreProductRequest $request)
    {
        $this->authorize('create', Product::class);
        $data = $request->validated();
        $product = $this->productRepo->create($data);

        $initial = (int) ($data['initial_quantity'] ?? 0);
        $warehouseId = isset($data['warehouse_id']) ? (int) $data['warehouse_id'] : null;
        if ($initial > 0) {
            $this->stockService->addStock(
                $product,
                $initial,
                __('pos.new_product_added'),
                null,
                'initial',
                null,
                $warehouseId,
            );
        }

        $this->audit('product.created', Product::class, (int) $product->id, ['name' => $product->name]);

        return $this->success(['product' => new ProductResource($product)], '', 201);
    }

    public function update(UpdateProductRequest $request, Product $product)
    {
        $this->authorize('update', $product);
        $old = $product->only(['name', 'price', 'cost_price']);
        $updated = $this->productRepo->update($product, $request->validated());
        $this->audit('product.updated', Product::class, (int) $updated->id, ['old' => $old, 'new' => $request->validated()]);

        return $this->success(['product' => new ProductResource($updated->fresh())]);
    }

    public function uploadImage(UploadProductImageRequest $request, Product $product)
    {
        $this->authorize('update', $product);
        $path = $this->imageUpload->uploadProductImage($request->file('image'), $product->image);
        $product->update(['image' => $path]);
        $this->audit('product.image_updated', Product::class, (int) $product->id, ['name' => $product->name]);

        return $this->success(['product' => new ProductResource($product->fresh())]);
    }

    public function destroy(Product $product)
    {
        $this->authorize('delete', $product);
        $this->productRepo->delete($product);
        $this->audit('product.deleted', Product::class, (int) $product->id, ['name' => $product->name]);

        return $this->success(message: __('pos.product_deleted'));
    }

    public function lookupByBarcode(Request $request)
    {
        $request->validate([
            'barcode' => 'required|string|max:100',
            'customer_group_id' => 'nullable|integer',
        ]);
        $barcode = trim($request->barcode);

        // ── 1. Main catalog — always read fresh from the DB, with live pricing ──
        $product = Product::with('unit:id,name,abbreviation')->where('barcode', $barcode)->first();
        if ($product) {
            $data = (new ProductResource($product))->toArray($request);
            $priceData = $this->pricing->getEffectivePrice($product->id, 1, $request->integer('customer_group_id') ?: null);
            $data['effective_price'] = $priceData['price'];
            $data['discount_pct'] = $priceData['discount_pct'];
            $data['price_rule'] = $priceData['rule'];
            $data['has_discount'] = $priceData['has_discount'];

            return $this->success(['found' => true, 'product' => $data, 'medicine' => null, 'external' => null]);
        }

        // ── 2. Pharmacy catalog (medicines table) ───────────────────────────────
        $medicine = Medicine::where('barcode', $barcode)->where('is_active', true)->first();

        // ── 3. Public databases (name + specs only, never a price) ──────────────
        $external = $medicine ? $this->medicineInfo($medicine) : $this->barcodeLookup->lookup($barcode);

        return $this->success([
            'found' => false,
            'product' => null,
            'external' => $external,
        ]);
    }

    /** Normalise a local pharmacy record to the same shape as BarcodeLookupService results. */
    private function medicineInfo(Medicine $m): array
    {
        $specs = [];
        foreach ([
            'name_en' => $m->name_en,
            'active_ingredient' => $m->generic_name,
            'strength' => $m->strength,
            'dosage_form' => $m->dosage_form,
            'manufacturer' => $m->manufacturer,
            'category' => $m->category,
            'prescription' => $m->requires_prescription ? 'Rx' : null,
        ] as $key => $value) {
            if (filled($value)) {
                $specs[] = ['key' => $key, 'value' => (string) $value];
            }
        }

        return [
            'source' => 'pharmacy',
            'source_url' => null,
            'name' => trim($m->name_ar . ($m->strength ? ' ' . $m->strength : '')),
            'name_ar' => $m->name_ar,
            'name_en' => $m->name_en,
            'brand' => $m->manufacturer,
            'category' => 'Pharmacy',
            'image_url' => null,
            'specs' => $specs,
        ];
    }

    public function addStock(AddStockRequest $request, Product $product)
    {
        $this->authorize('addStock', $product);
        $data = $request->validated();
        $this->stockService->addStock(
            $product,
            $data['quantity'],
            $data['reason'] ?? __('pos.manual_stock_add'),
            null,
            $data['reference_type'] ?? 'adjustment',
            null,
            isset($data['warehouse_id']) ? (int) $data['warehouse_id'] : null,
        );
        $this->audit('stock.added', Product::class, (int) $product->id, ['qty' => $data['quantity']]);

        return $this->success(['new_quantity' => $product->fresh()->quantity]);
    }
}
