<?php

namespace Tests\Feature;

use App\Exceptions\ReadOnlyException;
use App\Models\Asset;
use App\Models\User;
use App\Services\ReadOnlyMode;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReadOnlyModeTest extends TestCase
{
    private Asset $asset;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->asset = Asset::factory()->create(['name' => 'Before']);
        $this->admin = User::factory()->superuser()->create();
        config(['app.read_only' => true, 'hashing.rehash_on_login' => false]);
        // The factories above already built the session guard with the old setting.
        $this->app['auth']->forgetGuards();
    }

    protected function tearDown(): void
    {
        config(['app.read_only' => false, 'hashing.rehash_on_login' => true]);
        parent::tearDown();
    }

    public function test_pages_and_api_reads_still_work_and_say_so()
    {
        $this->actingAs($this->admin)->get(route('hardware.show', $this->asset))
            ->assertOk()->assertSee(trans('general.read_only_message'));
        $this->actingAsForApi($this->admin)->getJson(route('api.assets.show', $this->asset))->assertOk();
    }

    public function test_web_and_api_changes_are_refused()
    {
        $this->actingAs($this->admin)->delete(route('hardware.destroy', $this->asset))->assertStatus(423);
        $this->actingAsForApi($this->admin)
            ->patchJson(route('api.assets.update', $this->asset), ['name' => 'After'])
            ->assertStatus(423)->assertJson(['status' => 'error']);
        $this->assertSame('Before', $this->asset->fresh()->name);
        $this->assertNull($this->asset->fresh()->deleted_at);
    }

    public function test_code_that_never_passes_the_middleware_cannot_write()
    {
        $this->expectException(ReadOnlyException::class);
        DB::table('assets')->where('id', $this->asset->id)->update(['name' => 'After']);
    }

    public function test_signing_in_works()
    {
        $this->post('/login', ['username' => $this->admin->username, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($this->admin);
        $this->assertNotNull($this->admin->fresh()->last_login);
    }

    public function test_the_setting_stops_the_password_rehash_that_would_block_sign_in()
    {
        $this->assertTrue((require config_path('hashing.php'))['rehash_on_login']);
        putenv('SNIPE_READ_ONLY=true');
        $_ENV['SNIPE_READ_ONLY'] = $_SERVER['SNIPE_READ_ONLY'] = 'true';
        try {
            $this->assertFalse((require config_path('hashing.php'))['rehash_on_login']);
        } finally {
            putenv('SNIPE_READ_ONLY');
            unset($_ENV['SNIPE_READ_ONLY'], $_SERVER['SNIPE_READ_ONLY']);
        }
    }

    public function test_only_backups_stay_scheduled()
    {
        $schedule = new Schedule;
        (new \ReflectionMethod(\App\Console\Kernel::class, 'schedule'))
            ->invoke($this->app->make(\Illuminate\Contracts\Console\Kernel::class), $schedule);
        $this->assertCount(2, $schedule->events());
        foreach ($schedule->events() as $event) {
            $this->assertStringContainsString('backup', $event->command);
        }
    }

    public static function statements(): array
    {
        return [
            ['select * from `assets` for update', true],
            ['(select 1) union (select 2)', true],
            ['insert into `saml_nonces` (`nonce`) values (?)', true],
            ['insert into `login_attempts` (`username`) values (?)', true],
            ['update `users` set `last_login` = ?, `users`.`updated_at` = ? where `id` = ?', true],
            ['update `users` set `remember_token` = ? where `id` = ?', true],
            ['update `users` set `last_login` = ?, `permissions` = ? where `id` = ?', false],
            ['update `users` set `remember_token` = null', false],
            ['update `assets` set `last_login` = ? where `id` = ?', false],
            ['insert into `action_logs` (`note`) values (?)', false],
            ['insert ignore into `assets` (`name`) values (?)', false],
            ['delete from `assets`', false],
            ['truncate table `assets`', false],
            ['alter table `assets` add `x` int', false],
            ['with x as (select 1) update `assets` set `name` = ?', false],
        ];
    }

    #[DataProvider('statements')]
    public function test_which_statements_are_allowed(string $sql, bool $allowed)
    {
        $this->assertSame($allowed, ReadOnlyMode::allows($sql));
    }
}
