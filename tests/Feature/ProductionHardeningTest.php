<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SafeCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_neutralizes_formulas_and_preserves_quoted_text(): void
    {
        $stream = fopen('php://temp', 'w+');
        SafeCsv::write($stream, ['=1+1', "\t@SUM(A1)", '+123', '00123', '123.45', 'a,"b"\\c']);
        rewind($stream);
        $row = fgetcsv($stream, null, ',', '"', '');
        fclose($stream);
        $this->assertSame(["'=1+1", "'\t@SUM(A1)", "'+123", '00123', '123.45', 'a,"b"\\c'], $row);
    }

    public function test_admin_cannot_remove_own_access_and_false_means_inactive(): void
    {
        $admin = User::factory()->create(['role'=>'ADMIN', 'is_active'=>true]);
        $other = User::factory()->create(['role'=>'VIEWER', 'is_active'=>true]);
        $this->actingAs($admin)->put('/admin/users/'.$admin->id, ['role'=>'VIEWER','is_active'=>1])->assertSessionHasErrors('role');
        $this->assertSame('ADMIN', $admin->fresh()->role);
        $this->put('/admin/users/'.$other->id, ['role'=>'VIEWER','is_active'=>0])->assertRedirect();
        $this->assertFalse((bool) $other->fresh()->is_active);
    }

    public function test_authenticated_reports_are_private_and_assets_are_local(): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeader('X-Content-Type-Options','nosniff');
        $response->assertDontSee('cdn.tailwindcss.com')->assertDontSee('unpkg.com')->assertDontSee('cdn.jsdelivr.net');
        $response->assertSee('/build/assets/');
    }

    public function test_public_directory_has_no_exposed_data_files_and_vite_manifest_is_complete(): void
    {
        $exposed = array_filter(
            glob(public_path('*.{xlsx,xls,csv,txt,sql,zip}'), GLOB_BRACE) ?: [],
            fn (string $path) => basename($path) !== 'robots.txt'
        );
        $this->assertSame([], array_values($exposed));

        $manifestPath = public_path('build/manifest.json');
        $this->assertFileExists($manifestPath);
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        foreach ([
            'resources/css/app.css',
            'resources/js/app.js',
            'resources/js/payment-dashboard.js',
            'resources/js/job-cash-flow.js',
            'resources/js/job-cash-flow-workspace.js',
            'resources/js/ceo-dashboard.js',
        ] as $entry) {
            $this->assertArrayHasKey($entry, $manifest);
        }
    }
}
