<?php

declare(strict_types=1);

namespace App\Http\Controllers\OnlineOrders;

use App\Domain\Marketplace\Models\AmazonProduct;
use App\Domain\Marketplace\Services\AmazonLabelService;
use App\Http\Controllers\Controller;
use App\Support\Barcode\Code128;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

/**
 * Amazon Labels: one 50 × 25 mm sticker for each bottle sent to Amazon,
 * carrying Amazon's barcode with the product's name, MRP and dates. The
 * products are kept once; what prints can also be typed in by hand, or
 * counted off the label file Amazon gives for a shipment.
 */
class AmazonLabelController extends Controller
{
    /** Printed as a Code 128 barcode: plain letters, digits and signs. */
    private const string CODE = 'regex:/^[\x20-\x7E]+$/';

    public function __construct(private readonly AmazonLabelService $labels) {}

    public function index(Request $request): Response
    {
        $this->authorize('marketplace.view');
        $user = $request->user();

        return Inertia::render('amazon/labels', [
            'products' => AmazonProduct::query()->orderByDesc('is_active')->orderBy('product_name')->get()
                ->map(fn (AmazonProduct $p) => [
                    'id' => $p->id,
                    'product_name' => $p->product_name,
                    'fnsku' => $p->fnsku,
                    'seller_sku' => $p->seller_sku,
                    'mrp' => AmazonLabelService::money($p->mrp),
                    'is_active' => $p->is_active,
                ])->all(),
            'most' => AmazonLabelService::MOST,
            'lines' => AmazonLabelService::LINES,
            'can' => [
                'manage' => $user->can('marketplace.manage'),
                'print' => $this->canPrint($request),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('marketplace.manage');
        $product = AmazonProduct::create([...$this->validated($request), 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return back()->withToast('success', "{$product->product_name} added.");
    }

    public function update(Request $request, AmazonProduct $amazonProduct): RedirectResponse
    {
        $this->authorize('marketplace.manage');
        $amazonProduct->fill([...$this->validated($request, $amazonProduct), 'updated_by' => $request->user()->id])->save();

        return back()->withToast('success', "{$amazonProduct->product_name} saved.");
    }

    /**
     * The bars of any code, as shares of the barcode's width, so the screen
     * can draw a code typed in by hand.
     */
    public function bars(Request $request): JsonResponse
    {
        $this->authorize('marketplace.view');
        $data = $request->validate(['code' => ['required', 'string', 'max:32', self::CODE]]);

        try {
            return response()->json(['bars' => Code128::bars(trim($data['code']), 100.0)]);
        } catch (Throwable) {
            return response()->json(['bars' => null]);
        }
    }

    /**
     * Amazon's label file for a shipment, counted: each code and how many
     * stickers of it the file holds.
     */
    public function read(Request $request): JsonResponse
    {
        abort_unless($this->canPrint($request), 403);

        $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'max:20480']], [
            'file.mimes' => 'Upload the label PDF exactly as Amazon gave it.',
            'file.max' => 'A label file can be at most 20 MB.',
        ]);

        try {
            $counts = $this->labels->count((string) $request->file('file')->get());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'codes' => collect($counts)->map(fn (int $count, string $code) => ['code' => $code, 'count' => $count])->values()->all(),
            'total' => array_sum($counts),
        ]);
    }

    /**
     * Whatever is on the print list — products on file, or lines typed in
     * by hand — as one PDF.
     */
    public function print(Request $request): HttpResponse
    {
        abort_unless($this->canPrint($request), 403);

        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:'.AmazonLabelService::LINES],
            'lines.*.code' => ['required', 'string', 'max:32', self::CODE],
            'lines.*.name' => ['required', 'string', 'max:120'],
            'lines.*.mrp' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'lines.*.mfg' => ['nullable', 'date_format:Y-m'],
            'lines.*.exp' => ['nullable', 'date_format:Y-m'],
            'lines.*.copies' => ['required', 'integer', 'min:1', 'max:'.AmazonLabelService::MOST],
        ]);

        $month = fn (?string $v) => empty($v) ? null : CarbonImmutable::createFromFormat('!Y-m', $v);

        try {
            $pdf = $this->labels->pdf(array_map(fn (array $line): array => [
                'code' => $line['code'],
                'name' => $line['name'],
                'mrp' => $line['mrp'],
                'made' => $month($line['mfg'] ?? null),
                'expiry' => $month($line['exp'] ?? null),
                'copies' => (int) $line['copies'],
            ], array_values($data['lines'])));
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return $pdf->stream('amazon-labels-'.now()->format('Ymd-Hi').'.pdf');
    }

    private function canPrint(Request $request): bool
    {
        return $request->user()->can('marketplace.print') || $request->user()->can('marketplace.manage');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?AmazonProduct $product = null): array
    {
        $data = $request->validate([
            'product_name' => ['required', 'string', 'max:120'],
            'fnsku' => ['required', 'string', 'max:32', self::CODE, Rule::unique('amazon_products', 'fnsku')->ignore($product?->id)],
            'seller_sku' => ['nullable', 'string', 'max:64'],
            'mrp' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'fnsku.regex' => 'The Amazon code can hold only plain letters, digits and signs, as a barcode carries them.',
            'fnsku.unique' => 'Another product already has this Amazon code.',
        ]);

        return [...$data, 'fnsku' => strtoupper(trim($data['fnsku']))];
    }
}
