<?php

namespace Tests\Feature\Assets\Ui;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ImportHistoryGateTest extends TestCase
{
    public function test_posting_an_asset_history_import_needs_the_admin_permission()
    {
        $file = UploadedFile::fake()->createWithContent('history.csv', "Asset Tag,Name,Email\n");

        $this->actingAs(User::factory()->create())
            ->post(route('asset.process-import-history'), ['user_import_csv' => $file])
            ->assertForbidden();
    }
}
