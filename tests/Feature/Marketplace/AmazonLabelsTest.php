<?php

declare(strict_types=1);

namespace Tests\Feature\Marketplace;

use App\Domain\Access\Enums\RoleName;
use App\Domain\Marketplace\Models\AmazonProduct;
use App\Domain\Marketplace\Services\AmazonLabelService;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Amazon Labels: one 50 × 25 mm sticker a bottle, two to a 100 × 25 mm
 * row, from products on file, lines typed by hand, or Amazon's own label
 * file counted.
 */
class AmazonLabelsTest extends TestCase
{
    use RefreshDatabase;

    private User $office;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->office = User::factory()->create();
        $this->office->assignRole(RoleName::SuperAdmin->value);

        // The migration adds the products on a live database; the test
        // database is shared, so they are made here.
        AmazonProduct::query()->delete();
        AmazonProduct::create(['product_name' => 'Rahat Rooh Medicated Oil 300ml', 'fnsku' => 'X002IKTMQL', 'seller_sku' => 'Medicated_Oil_300ml', 'mrp' => '280']);
        AmazonProduct::create(['product_name' => 'Rahat Rooh Sukoon Oil 200ml', 'fnsku' => 'X002M9Y28L', 'seller_sku' => 'SUKOON OIL_200ml', 'mrp' => '290']);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(array $overrides = []): array
    {
        return ['code' => 'X002IKTMQL', 'name' => 'Rahat Rooh Medicated Oil 300ml', 'mrp' => '280', 'mfg' => '2026-11', 'exp' => '2029-10', 'copies' => 3, ...$overrides];
    }

    #[Test]
    public function the_screen_lists_the_products_on_file(): void
    {
        $this->actingAs($this->office)->get(route('amazon-labels.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('amazon/labels')
                ->has('products', 2)
                ->where('products.0.fnsku', 'X002IKTMQL')
                ->where('products.0.mrp', '280')
                ->where('most', AmazonLabelService::MOST)
                ->where('can.manage', true)
                ->where('can.print', true));
    }

    #[Test]
    public function a_product_is_added_and_changed_and_a_code_is_never_used_twice(): void
    {
        $new = ['product_name' => 'Rahat Rooh Lauki Oil 200ml', 'fnsku' => 'x002lauki1', 'seller_sku' => '', 'mrp' => '260'];

        $this->actingAs($this->office)->post(route('amazon-labels.store'), $new)->assertSessionHasNoErrors();
        $product = AmazonProduct::query()->where('fnsku', 'X002LAUKI1')->sole();

        $this->actingAs($this->office)->post(route('amazon-labels.store'), $new)->assertSessionHasErrors('fnsku');
        $this->actingAs($this->office)->post(route('amazon-labels.store'), [...$new, 'fnsku' => 'ल'])->assertSessionHasErrors('fnsku');

        $this->actingAs($this->office)->patch(route('amazon-labels.update', $product), [...$new, 'mrp' => '275', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertSame(['275.00', false], [$product->refresh()->mrp, $product->is_active]);
    }

    #[Test]
    public function products_on_file_and_lines_typed_by_hand_print_in_one_file_two_to_a_row(): void
    {
        $typed = $this->line(['code' => 'X00TYPED01', 'name' => 'Typed By Hand 100ml', 'mrp' => '99.5', 'mfg' => '', 'exp' => '', 'copies' => 2]);

        $response = $this->actingAs($this->office)->get(route('amazon-labels.print', ['lines' => [$this->line(), $typed]]));
        $response->assertOk()->assertHeader('content-type', 'application/pdf');

        // Five labels: three rows of the roll, each a page 100 × 25 mm.
        $pdf = app(AmazonLabelService::class)->pdf([
            ['code' => 'X002IKTMQL', 'name' => 'Rahat Rooh Medicated Oil 300ml', 'mrp' => '280', 'made' => CarbonImmutable::parse('2026-11-01'), 'expiry' => CarbonImmutable::parse('2029-10-01'), 'copies' => 3],
            ['code' => 'X00TYPED01', 'name' => 'Typed By Hand 100ml', 'mrp' => '99.5', 'made' => null, 'expiry' => null, 'copies' => 2],
        ]);
        $pdf->render();
        $this->assertSame(3, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $this->assertEqualsWithDelta(283.46, $pdf->getDomPDF()->getCanvas()->get_width(), 0.1);
        $this->assertEqualsWithDelta(70.87, $pdf->getDomPDF()->getCanvas()->get_height(), 0.1);
    }

    #[Test]
    public function a_line_that_cannot_print_is_refused(): void
    {
        $print = fn (array $line) => $this->actingAs($this->office)->get(route('amazon-labels.print', ['lines' => [$line]]));

        $print($this->line(['name' => '']))->assertSessionHasErrors('lines.0.name');
        $print($this->line(['code' => '']))->assertSessionHasErrors('lines.0.code');
        $print($this->line(['mrp' => '0']))->assertSessionHasErrors('lines.0.mrp');
        $print($this->line(['copies' => 0]))->assertSessionHasErrors('lines.0.copies');
        $print($this->line(['exp' => '2026-11']))->assertStatus(422);
        $this->actingAs($this->office)->get(route('amazon-labels.print'))->assertSessionHasErrors('lines');

        $this->expectException(InvalidArgumentException::class);
        app(AmazonLabelService::class)->pdf(array_fill(0, 3, ['code' => 'X002IKTMQL', 'name' => 'Oil', 'mrp' => '1', 'made' => null, 'expiry' => null, 'copies' => 1000]));
    }

    #[Test]
    public function amazons_label_file_is_counted_code_by_code(): void
    {
        $stickers = [...array_fill(0, 5, 'X002IKTMQL'), ...array_fill(0, 2, 'X002M9Y28L'), 'X00NEWCOD1'];
        $html = collect($stickers)->map(fn (string $code) => "<p>{$code}</p><p>Rahat Rooh Ayurvedic Me...axing Scalp Champi Care</p><p>New</p>")->implode('');
        $file = UploadedFile::fake()->createWithContent('Labels.pdf', Pdf::loadHTML($html)->output());

        $this->actingAs($this->office)->post(route('amazon-labels.read'), ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['total' => 8, 'codes' => [
                ['code' => 'X002IKTMQL', 'count' => 5],
                ['code' => 'X002M9Y28L', 'count' => 2],
                ['code' => 'X00NEWCOD1', 'count' => 1],
            ]]);

        $empty = UploadedFile::fake()->createWithContent('Other.pdf', Pdf::loadHTML('<p>No codes here</p>')->output());
        $this->actingAs($this->office)->post(route('amazon-labels.read'), ['file' => $empty], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'No Amazon codes were found in this file. Upload the product label PDF Amazon gives for a shipment.');
    }

    #[Test]
    public function the_bars_of_a_typed_code_are_given_to_the_screen(): void
    {
        $bars = $this->actingAs($this->office)->getJson(route('amazon-labels.bars', ['code' => 'X00TYPED01']))->assertOk()->json('bars');
        $this->assertGreaterThan(20, count($bars));
        $this->assertLessThanOrEqual(100.0, $bars[count($bars) - 1][0] + $bars[count($bars) - 1][1]);
    }

    #[Test]
    public function only_those_who_may_print_can_print_or_read_a_file(): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->get(route('amazon-labels.index'))->assertForbidden();
        $this->actingAs($viewer)->get(route('amazon-labels.print', ['lines' => [$this->line()]]))->assertForbidden();
        $this->actingAs($viewer)->post(route('amazon-labels.store'), [])->assertForbidden();
    }
}
