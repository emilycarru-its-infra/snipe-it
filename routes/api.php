<?php

use App\Http\Controllers\Admin\ToolbarController;
use App\Http\Controllers\Api;
use App\Http\Controllers\EmailsController;
use App\Http\Controllers\PreferencesController;
use App\Services\Settings\SettingsPages;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Client;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::group(['prefix' => 'v1', 'middleware' => ['api', 'api-throttle:api']], function () {

    Route::get('/', function () {
        return response()->json(
            [
                'status' => 'error',
                'message' => '404 endpoint not found. This is the base URL for the API and does not return anything itself. Please check the API reference at https://snipe-it.readme.io/reference to find a valid API endpoint.',
                'payload' => null,
            ], 404);
    });

    Route::withoutMiddleware(['api'])->get('/client', function () {
        $client = Client::firstOrCreate(
            ['redirect' => 'com.grokability.snipeitmobile://home'],
            [
                'name' => 'Snipe-IT Mobile App',
                'user_id' => null,
                'secret' => '',
                'personal_access_client' => false,
                'password_client' => false,
                'revoked' => false,
            ]);

        return response()->json([
            'client_id' => $client->id,
        ]);
    });

    /**
     * Account routes
     */
    Route::group(['prefix' => 'account'], function () {

        Route::get('requests',
            [
                Api\ProfileController::class,
                'requestedAssets',
            ]
        )->name('api.assets.requested');

        Route::get('eulas',
            [
                Api\ProfileController::class,
                'eulas',
            ]
        )->name('api.self.eulas');

        Route::post('request/{asset}', [Api\CheckoutRequest::class, 'store'])->name('api.assets.requests.store');
        Route::post('request/{asset}/cancel', [Api\CheckoutRequest::class, 'destroy'])->name('api.assets.requests.destroy');

        Route::get('requestable/hardware',
            [
                Api\AssetsController::class,
                'requestable',
            ]
        )->name('api.assets.requestable');

        Route::post('personal-access-tokens',
            [
                Api\ProfileController::class,
                'createApiToken',
            ]
        )->name('api.personal-access-token.create');

        Route::get('personal-access-tokens',
            [
                Api\ProfileController::class,
                'showApiTokens',
            ]
        )->name('api.personal-access-token.index');

        Route::delete('personal-access-tokens/{tokenId}',
            [
                Api\ProfileController::class,
                'deleteApiToken',
            ]
        )->name('api.personal-access-token.delete');

    }); // end account group

    /**
     * Accessories routes
     */
    Route::group(['prefix' => 'accessories'], function () {

        Route::get('{accessory}/history',
            [
                Api\AccessoriesController::class,
                'history',
            ]
        )->name('api.accessories.history')->withTrashed();

        Route::get('{accessory}/checkedout',
            [
                Api\AccessoriesController::class,
                'checkedout',
            ]
        )->name('api.accessories.checkedout');

        Route::post('{accessory}/checkout',
            [
                Api\AccessoriesController::class,
                'checkout',
            ]
        )->name('api.accessories.checkout');

        Route::post('{accessory}/checkin',
            [
                Api\AccessoriesController::class,
                'checkin',
            ]
        )->name('api.accessories.checkin');

        Route::get('selectlist',
            [
                Api\AccessoriesController::class,
                'selectlist',
            ]
        )->name('api.accessories.selectlist');

    }); // end accessories group

    Route::resource('accessories',
        Api\AccessoriesController::class,
        ['names' => [
            'index' => 'api.accessories.index',
            'show' => 'api.accessories.show',
            'update' => 'api.accessories.update',
            'store' => 'api.accessories.store',
            'destroy' => 'api.accessories.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['accessory' => 'accessory_id'],
        ]
    );

    /**
     * Categories API routes
     */
    Route::group(['prefix' => 'categories'], function () {

        Route::get('{item_type}/selectlist',
            [
                Api\CategoriesController::class,
                'selectlist',
            ]
        )->name('api.categories.selectlist');

    });

    Route::resource('categories',
        Api\CategoriesController::class,
        ['names' => [
            'index' => 'api.categories.index',
            'show' => 'api.categories.show',
            'update' => 'api.categories.update',
            'store' => 'api.categories.store',
            'destroy' => 'api.categories.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['category' => 'category_id'],
        ]
    ); // end category API routes

    /**
     * Deployments API routes — staff-blackout upsert called by the
     * deployment-staff-sync function mirroring M365 calendar OOO events.
     */
    Route::group(['prefix' => 'deployments'], function () {

        Route::get('blackouts',
            [
                Api\DeploymentBlackoutsController::class,
                'index',
            ]
        )->name('api.deployments.blackouts.index');

        Route::post('blackouts',
            [
                Api\DeploymentBlackoutsController::class,
                'store',
            ]
        )->name('api.deployments.blackouts.store');

        Route::patch('blackouts/{blackout}',
            [
                Api\DeploymentBlackoutsController::class,
                'update',
            ]
        )->name('api.deployments.blackouts.update');

        Route::delete('blackouts/{blackout}',
            [
                Api\DeploymentBlackoutsController::class,
                'destroy',
            ]
        )->name('api.deployments.blackouts.destroy');

        // The full module over the API: catalogs, waves, items (with the
        // same Planned→Ordered gate as the board), forecast candidates and
        // the decommissioning lane — so planning can run agentically.
        Route::get('stages', [Api\DeploymentsController::class, 'stages'])
            ->name('api.deployments.stages');
        Route::post('stages', [Api\DeploymentCatalogController::class, 'store'])
            ->defaults('catalog', 'stages')
            ->name('api.deployments.stages.store');
        Route::get('stages/{id}', [Api\DeploymentCatalogController::class, 'show'])
            ->defaults('catalog', 'stages')->whereNumber('id')
            ->name('api.deployments.stages.show');
        Route::patch('stages/{id}', [Api\DeploymentCatalogController::class, 'update'])
            ->defaults('catalog', 'stages')->whereNumber('id')
            ->name('api.deployments.stages.update');
        Route::delete('stages/{id}', [Api\DeploymentCatalogController::class, 'destroy'])
            ->defaults('catalog', 'stages')->whereNumber('id')
            ->name('api.deployments.stages.destroy');
        Route::post('types', [Api\DeploymentCatalogController::class, 'store'])
            ->defaults('catalog', 'types')
            ->name('api.deployments.types.store');
        Route::get('types/{id}', [Api\DeploymentCatalogController::class, 'show'])
            ->defaults('catalog', 'types')->whereNumber('id')
            ->name('api.deployments.types.show');
        Route::patch('types/{id}', [Api\DeploymentCatalogController::class, 'update'])
            ->defaults('catalog', 'types')->whereNumber('id')
            ->name('api.deployments.types.update');
        Route::delete('types/{id}', [Api\DeploymentCatalogController::class, 'destroy'])
            ->defaults('catalog', 'types')->whereNumber('id')
            ->name('api.deployments.types.destroy');
        Route::get('types', [Api\DeploymentsController::class, 'types'])
            ->name('api.deployments.types');

        Route::get('waves', [Api\DeploymentsController::class, 'wavesIndex'])
            ->name('api.deployments.waves.index');
        Route::post('waves', [Api\DeploymentsController::class, 'wavesStore'])
            ->name('api.deployments.waves.store');
        Route::get('waves/{wave}', [Api\DeploymentsController::class, 'wavesShow'])
            ->name('api.deployments.waves.show');
        Route::patch('waves/{wave}', [Api\DeploymentsController::class, 'wavesUpdate'])
            ->name('api.deployments.waves.update');
        Route::delete('waves/{wave}', [Api\DeploymentsController::class, 'wavesDestroy'])
            ->name('api.deployments.waves.destroy');
        Route::get('waves/{wave}/announce', [Api\DeploymentsController::class, 'announceShow'])
            ->name('api.deployments.waves.announce.show');
        Route::post('waves/{wave}/announce', [Api\DeploymentsController::class, 'announceStore'])
            ->name('api.deployments.waves.announce');

        Route::post('waves/{wave}/items', [Api\DeploymentsController::class, 'itemsStore'])
            ->name('api.deployments.items.store');
        Route::patch('items/{item}', [Api\DeploymentsController::class, 'itemsUpdate'])
            ->name('api.deployments.items.update');
        Route::delete('items/{item}', [Api\DeploymentsController::class, 'itemsDestroy'])
            ->name('api.deployments.items.destroy');

        Route::get('forecast', [Api\DeploymentsController::class, 'forecast'])
            ->name('api.deployments.planning');
        Route::get('decommission', [Api\DeploymentsController::class, 'decommission'])
            ->name('api.deployments.decommission');

        Route::get('checks', [Api\InventoryChecksController::class, 'index'])
            ->name('api.deployments.checks.index');
        Route::post('checks/start', [Api\InventoryChecksController::class, 'start'])
            ->name('api.deployments.checks.start');
        Route::post('checks/displays', [Api\InventoryChecksController::class, 'displays'])
            ->name('api.deployments.checks.displays');
        Route::post('checks/{check}/confirm', [Api\InventoryChecksController::class, 'confirm'])
            ->name('api.deployments.checks.confirm');
        Route::post('checks/{check}/undo', [Api\InventoryChecksController::class, 'undo'])
            ->name('api.deployments.checks.undo');
        Route::post('checks/{check}/reopen', [Api\InventoryChecksController::class, 'reopen'])
            ->name('api.deployments.checks.reopen');
        Route::post('checks/{check}/same', [Api\InventoryChecksController::class, 'sameDisplay'])
            ->name('api.deployments.checks.same');
        Route::post('checks/{check}/close', [Api\InventoryChecksController::class, 'closeDisplay'])
            ->name('api.deployments.checks.close');

        Route::get('storage', [Api\StorageController::class, 'index'])
            ->name('api.deployments.storage.index');
        Route::post('storage/move', [Api\StorageController::class, 'move'])
            ->name('api.deployments.storage.move');
        Route::post('storage/stage-move', [Api\StorageController::class, 'moveStaged'])
            ->name('api.deployments.storage.stage-move');
        Route::put('storage/rooms/{location}', [Api\StorageController::class, 'room'])
            ->name('api.deployments.storage.room');
        Route::put('storage/config', [Api\StorageController::class, 'config'])
            ->name('api.deployments.storage.config');

    });

    /**
     * Buyouts — the decommissioning lane's purchase path, fully writable, so
     * chasing a stalled one does not have to happen in the browser.
     */
    Route::group(['prefix' => 'buyouts'], function () {
        Route::get('/', [Api\AssetBuyoutsController::class, 'index'])
            ->name('api.buyouts.index');
        Route::post('/', [Api\AssetBuyoutsController::class, 'store'])
            ->name('api.buyouts.store');
        Route::get('{buyout}', [Api\AssetBuyoutsController::class, 'show'])
            ->name('api.buyouts.show');
        Route::patch('{buyout}', [Api\AssetBuyoutsController::class, 'update'])
            ->name('api.buyouts.update');
        Route::post('{buyout}/quote', [Api\AssetBuyoutsController::class, 'quote'])
            ->name('api.buyouts.quote');
        Route::post('{buyout}/payroll-notice', [Api\AssetBuyoutsController::class, 'payrollNotice'])
            ->name('api.buyouts.payroll_notice');
        Route::post('{buyout}/agreement', [Api\AssetBuyoutsController::class, 'agreement'])
            ->name('api.buyouts.agreement');
        Route::delete('{buyout}', [Api\AssetBuyoutsController::class, 'destroy'])
            ->name('api.buyouts.destroy');
    });

    /**
     * Lease-return pickups — the decommissioning lane's way back to the
     * lessor, so a pickup can be requested and closed without the browser.
     */
    Route::group(['prefix' => 'lease-pickups'], function () {
        Route::get('/', [Api\LeasePickupsController::class, 'index'])
            ->name('api.lease-pickups.index');
        Route::post('/', [Api\LeasePickupsController::class, 'store'])
            ->name('api.lease-pickups.store');
        Route::get('{pickup}', [Api\LeasePickupsController::class, 'show'])
            ->name('api.lease-pickups.show');
        Route::post('{pickup}/schedule', [Api\LeasePickupsController::class, 'schedule'])
            ->name('api.lease-pickups.schedule');
        Route::post('{pickup}/picked-up', [Api\LeasePickupsController::class, 'pickedUp'])
            ->name('api.lease-pickups.picked-up');
        Route::post('{pickup}/cancel', [Api\LeasePickupsController::class, 'cancel'])
            ->name('api.lease-pickups.cancel');
    });

    /**
     * Recycling and donation pickups: what is waiting, and every run.
     */
    Route::group(['prefix' => 'disposal-runs'], function () {
        Route::get('/', [Api\DisposalRunsController::class, 'index'])->name('api.disposal-runs.index');
        Route::post('/', [Api\DisposalRunsController::class, 'store'])->name('api.disposal-runs.store');
        Route::get('{run}', [Api\DisposalRunsController::class, 'show'])->name('api.disposal-runs.show');
        Route::patch('{run}', [Api\DisposalRunsController::class, 'update'])->name('api.disposal-runs.update');
        Route::post('{run}/assets', [Api\DisposalRunsController::class, 'add'])->name('api.disposal-runs.add');
        Route::delete('{run}/assets/{asset}', [Api\DisposalRunsController::class, 'remove'])->whereNumber('asset')->name('api.disposal-runs.remove');
        Route::post('{run}/picked-up', [Api\DisposalRunsController::class, 'pickedUp'])->name('api.disposal-runs.picked-up');
        Route::post('{run}/cancel', [Api\DisposalRunsController::class, 'cancel'])->name('api.disposal-runs.cancel');
        Route::post('{run}/undo-picked-up', [Api\DisposalRunsController::class, 'undoPickedUp'])->name('api.disposal-runs.undo-picked-up');
        Route::post('{run}/reopen', [Api\DisposalRunsController::class, 'reopen'])->name('api.disposal-runs.reopen');
    });

    // GUI-editable toolbar — readable and writable by admins, so the
    // chrome itself can be reshaped agentically.
    Route::get('settings/toolbar', [ToolbarController::class, 'apiShow'])
        ->name('api.settings.toolbar.show');
    Route::put('settings/toolbar', [ToolbarController::class, 'apiUpdate'])
        ->name('api.settings.toolbar.update');

    /**
     * Companies API routes
     */
    Route::group(['prefix' => 'companies'], function () {

        Route::get('selectlist',
            [
                Api\CompaniesController::class,
                'selectlist',
            ]
        )->name('api.companies.selectlist');

    });

    Route::resource('companies',
        Api\CompaniesController::class,
        ['names' => [
            'index' => 'api.companies.index',
            'show' => 'api.companies.show',
            'update' => 'api.companies.update',
            'store' => 'api.companies.store',
            'destroy' => 'api.companies.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['company' => 'company_id'],
        ]
    ); // end companies API routes

    /**
     * Departments API routes
     */
    Route::group(['prefix' => 'departments'], function () {

        Route::get('selectlist',
            [
                Api\DepartmentsController::class,
                'selectlist',
            ]
        )->name('api.departments.selectlist');

    });

    Route::resource('departments',
        Api\DepartmentsController::class,
        ['names' => [
            'index' => 'api.departments.index',
            'show' => 'api.departments.show',
            'update' => 'api.departments.update',
            'store' => 'api.departments.store',
            'destroy' => 'api.departments.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['department' => 'department_id'],
        ]
    ); // end departments API routes

    /**
     * Components API routes
     */
    Route::group(['prefix' => 'components'], function () {

        Route::get('{component}/history',
            [
                Api\ComponentsController::class,
                'history',
            ]
        )->name('api.components.history')->withTrashed();

        Route::get('selectlist',
            [
                Api\ComponentsController::class,
                'selectlist',
            ]
        )->name('api.components.selectlist');

        Route::get('{component}/assets',
            [
                Api\ComponentsController::class,
                'getAssets',
            ]
        )->name('api.components.assets');

    });
    Route::post('components/{id}/checkin',
        [
            Api\ComponentsController::class,
            'checkin',
        ]
    )->name('api.components.checkin');

    Route::post('components/{id}/checkout',
        [
            Api\ComponentsController::class,
            'checkout',
        ]
    )->name('api.components.checkout');

    Route::resource('components',
        Api\ComponentsController::class,
        ['names' => [
            'index' => 'api.components.index',
            'show' => 'api.components.show',
            'update' => 'api.components.update',
            'store' => 'api.components.store',
            'destroy' => 'api.components.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['component' => 'component_id'],
        ]
    ); // end components API routes

    /**
     * Consumables API routes
     */
    Route::group(['prefix' => 'consumables'], function () {

        Route::get('{consumable}/history',
            [
                Api\ConsumablesController::class,
                'history',
            ]
        )->name('api.consumables.history')->withTrashed();

        Route::get('selectlist',
            [
                Api\ConsumablesController::class,
                'selectlist',
            ]
        )->name('api.consumables.selectlist');

        Route::get('{id}/users',
            [
                Api\ConsumablesController::class,
                'getDataView',
            ]
        )->name('api.consumables.show.users');

        Route::post('{consumable}/checkout',
            [
                Api\ConsumablesController::class,
                'checkout',
            ]
        )->name('api.consumables.checkout');

    });

    Route::resource('consumables',
        Api\ConsumablesController::class,
        ['names' => [
            'index' => 'api.consumables.index',
            'show' => 'api.consumables.show',
            'update' => 'api.consumables.update',
            'store' => 'api.consumables.store',
            'destroy' => 'api.consumables.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['consumable' => 'consumable_id'],
        ]
    ); // end consumables API routes

    /**
     * Depreciations API routes
     */
    Route::resource('depreciations',
        Api\DepreciationsController::class,
        ['names' => [
            'index' => 'api.depreciations.index',
            'show' => 'api.depreciations.show',
            'update' => 'api.depreciations.update',
            'store' => 'api.depreciations.store',
            'destroy' => 'api.depreciations.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['depreciations' => 'depreciation_id'],
        ]
    ); // end depreciations API routes

    Route::get('reports/depreciation',
        [
            Api\AssetsController::class,
            'index',
        ]
    )->name('api.depreciation-report.index');

    /**
     * Fields API routes
     */
    Route::group(['prefix' => 'fields'], function () {

        Route::post('fieldsets/{id}/order',
            [
                Api\CustomFieldsController::class,
                'postReorder',
            ]
        )->name('api.customfields.order');

        Route::post('{field}/associate',
            [
                Api\CustomFieldsController::class,
                'associate',
            ]
        )->name('api.customfields.associate');

        Route::post('{field}/disassociate',
            [
                Api\CustomFieldsController::class,
                'disassociate',
            ]
        )->name('api.customfields.disassociate');
    });

    Route::resource('fields',
        Api\CustomFieldsController::class,
        ['names' => [
            'index' => 'api.customfields.index',
            'show' => 'api.customfields.show',
            'update' => 'api.customfields.update',
            'store' => 'api.customfields.store',
            'destroy' => 'api.customfields.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['field' => 'field_id'],
        ]
    ); // end custom fields API routes

    /**
     * Fieldsets API routes
     */
    Route::group(['prefix' => 'fieldsets'], function () {

        Route::post('{fieldset}/fields',
            [
                Api\CustomFieldsetsController::class,
                'fields',
            ]
        )->name('api.fieldsets.fields');

        Route::post('{fieldset}/fields/{model}',
            [
                Api\CustomFieldsetsController::class,
                'fieldsWithDefaultValues',
            ]
        )->name('api.fieldsets.fields-with-default-value');

    });

    Route::resource('fieldsets',
        Api\CustomFieldsetsController::class,
        ['names' => [
            'index' => 'api.fieldsets.index',
            'show' => 'api.fieldsets.show',
            'update' => 'api.fieldsets.update',
            'store' => 'api.fieldsets.store',
            'destroy' => 'api.fieldsets.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['fieldset' => 'fieldset_id'],
        ]
    ); // end custom fieldsets API routes

    /**
     * Field groups — the boxes custom fields are grouped into on the asset
     * page, with the same gates as the Field Groups admin page.
     */
    Route::get('field-groups', [Api\FieldGroupsController::class, 'index'])
        ->name('api.field-groups.index');
    Route::post('field-groups', [Api\FieldGroupsController::class, 'store'])
        ->name('api.field-groups.store');
    Route::post('field-groups/assign/{field}', [Api\FieldGroupsController::class, 'assign'])
        ->name('api.field-groups.assign');
    Route::get('field-groups/{group}', [Api\FieldGroupsController::class, 'show'])
        ->name('api.field-groups.show');
    Route::patch('field-groups/{group}', [Api\FieldGroupsController::class, 'update'])
        ->name('api.field-groups.update');
    Route::delete('field-groups/{group}', [Api\FieldGroupsController::class, 'destroy'])
        ->name('api.field-groups.destroy');

    /**
     * Groups API routes
     */
    Route::resource('groups',
        Api\GroupsController::class,
        ['names' => [
            'index' => 'api.groups.index',
            'show' => 'api.groups.show',
            'update' => 'api.groups.update',
            'store' => 'api.groups.store',
            'destroy' => 'api.groups.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['group' => 'group_id'],
        ]
    ); // end groups API routes

    /**
     * Assets API routes
     */
    Route::group(['prefix' => 'hardware'], function () {

        // Purchase and EOL dates for many assets at once, for back-filling
        // what the planning forecast needs. See AssetDatesController.
        Route::post('dates', [Api\AssetDatesController::class, 'update'])
            ->name('api.assets.dates');

        Route::get('selectlist',
            [
                Api\AssetsController::class,
                'selectlist',
            ]
        )->name('assets.selectlist');

        Route::get('{asset}/licenses',
            [
                Api\AssetsController::class,
                'licenses',
            ]
        )->name('api.assets.licenselist');

        Route::get('{asset}/history',
            [
                Api\AssetsController::class,
                'history',
            ]
        )->name('api.assets.history')->withTrashed();

        Route::get('{asset}/agreements',
            [
                Api\AssetsController::class,
                'agreements',
            ]
        )->name('api.assets.agreements');

        Route::get('bytag/{tag}',
            [
                Api\AssetsController::class,
                'showByTag',
            ]
        )->name('assets.show.bytag');

        Route::get('bytag/{any}',
            [
                Api\AssetsController::class,
                'showByTag',
            ]
        )->name('api.assets.show.bytag')
            ->where('any', '.*');

        Route::post('bytag/{any}/checkout',
            [
                Api\AssetsController::class,
                'checkoutByTag',
            ]
        )->name('api.assets.checkout.bytag');

        Route::post('bytag/{any}/checkin',
            [
                Api\AssetsController::class,
                'checkinbytag',
            ]
        )->name('api.asset.checkinbytagPath');

        Route::post('checkinbytag',
            [
                Api\AssetsController::class,
                'checkinbytag',
            ]
        )->name('api.asset.checkinbytag');

        Route::get('byserial/{any}',
            [
                Api\AssetsController::class,
                'showBySerial',
            ]
        )->name('api.assets.show.byserial')
            ->where('any', '.*');

        // This gets the "due or overdue" API endpoints for audit/audits and checkins
        Route::get('{action}/{upcoming_status}',
            [
                Api\AssetsController::class,
                'index',
            ]
        )->name('api.assets.list-upcoming')
            ->where(['action' => 'audit|audits|checkins', 'upcoming_status' => 'due|overdue|due-or-overdue']);

        // Legacy URL for audit
        Route::post('audit',
            [
                Api\AssetsController::class,
                'audit',
            ]
        )->name('api.asset.audit.legacy');

        // Newer url for audit
        Route::post('{asset}/audit',
            [
                Api\AssetsController::class,
                'audit',
            ]
        )->name('api.asset.audit');

        Route::post('{id}/checkin',
            [
                Api\AssetsController::class,
                'checkin',
            ]
        )->name('api.asset.checkin');

        Route::post('{id}/checkout',
            [
                Api\AssetsController::class,
                'checkout',
            ]
        )->name('api.asset.checkout');

        Route::post('{asset_id}/restore',
            [
                Api\AssetsController::class,
                'restore',
            ]
        )->name('api.assets.restore');

        /** Begin assigned routes */
        Route::get('{asset}/assigned/assets',
            [
                Api\AssetsController::class,
                'assignedAssets',
            ]
        )->name('api.assets.assigned_assets');

        Route::get('{asset}/assigned/accessories',
            [
                Api\AssetsController::class,
                'assignedAccessories',
            ]
        )->name('api.assets.assigned_accessories');

        Route::get('{asset}/assigned/components',
            [
                Api\AssetsController::class,
                'assignedComponents',
            ]
        )->name('api.assets.assigned_components');
        /** End assigned routes */
    });

    // pulling this out of resource route group to begin normalizing for route-model binding.
    // this would probably keep working with the resource route group, but the general practice is for
    // the model name to be the parameter - and i think it's a good differentiation in the code while we convert the others.
    Route::patch('/hardware/{asset}', [Api\AssetsController::class, 'update'])->name('api.assets.update');
    Route::put('/hardware/{asset}', [Api\AssetsController::class, 'update'])->name('api.assets.put-update');

    Route::resource('hardware',
        Api\AssetsController::class,
        ['names' => [
            'index' => 'api.assets.index',
            'show' => 'api.assets.show',
            'store' => 'api.assets.store',
            'destroy' => 'api.assets.destroy',
        ],
            'except' => ['create', 'edit', 'update'],
            'parameters' => ['asset' => 'asset_id'],
        ]
    ); // end assets API routes

    /**
     * Asset maintenances API routes
     */
    Route::get('/maintenances/{maintenance}/history',
        [
            Api\MaintenancesController::class,
            'history',
        ]
    )->name('api.maintenances.history')->withTrashed();

    Route::resource('maintenances',
        Api\MaintenancesController::class,
        ['names' => [
            'index' => 'api.maintenances.index',
            'show' => 'api.maintenances.show',
            'update' => 'api.maintenances.update',
            'store' => 'api.maintenances.store',
            'destroy' => 'api.maintenances.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['maintenance' => 'maintenance_id'],
        ]
    ); // end assets API routes

    /**
     * Imports API routes
     */
    Route::group(['prefix' => 'imports'], function () {

        Route::post('process/{import}',
            [
                Api\ImportController::class,
                'process',
            ]
        )->name('api.imports.importFile');

    });

    Route::resource('imports',
        Api\ImportController::class,
        ['names' => [
            'index' => 'api.imports.index',
            'show' => 'api.imports.show',
            'update' => 'api.imports.update',
            'store' => 'api.imports.store',
            'destroy' => 'api.imports.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['import' => 'import_id'],
        ]
    ); // end imports API routes

    // Reseller price lists — token-authed, so the purchasing catalog can be
    // refreshed on a deployed environment. The App Service containers run no
    // shell, so this is the only headless route in; `catalog:import` only
    // reaches local and dev boxes.
    Route::post('catalog/price-list', [Api\CatalogImportController::class, 'store'])
        ->name('api.catalog.price-list');

    Route::post('catalog/relink', [Api\CatalogImportController::class, 'relink'])
        ->name('api.catalog.relink');

    Route::post('catalog/apple-sync', [Api\CatalogImportController::class, 'appleSync'])
        ->name('api.catalog.apple-sync');

    // Storefront curation — visibility, order, the asset model behind a row
    // and its picture. Same no-shell reason as the import above: without
    // this the shelf could only be arranged through the SSO-gated admin
    // form, so nothing could tidy it on a deployed environment.
    Route::get('catalog-items', [Api\CatalogItemsController::class, 'index'])
        ->name('api.catalog-items.index');

    Route::post('catalog-items', [Api\CatalogItemsController::class, 'store'])
        ->name('api.catalog-items.store');

    // Fill in the pictures the catalog is missing from the vendor's own
    // product pages. Catalog administration, so it rides the orders
    // permission the rest of this controller does.
    Route::post('catalog-items/backfill-images', [Api\CatalogItemsController::class, 'backfillImages'])
        ->name('api.catalog-items.backfill-images');

    // A row built from a vendor product link rather than keyed field by
    // field. Same permission as browsing the catalog, because this is the
    // store's own self-serve path and not catalog administration.
    Route::post('catalog-items/from-link', [Api\CatalogItemsController::class, 'fromLink'])
        ->name('api.catalog-items.from-link');

    Route::match(['put', 'patch'], 'catalog-items/{catalogItem}', [Api\CatalogItemsController::class, 'update'])
        ->name('api.catalog-items.update');

    Route::delete('catalog-items/{catalogItem}', [Api\CatalogItemsController::class, 'destroy'])
        ->name('api.catalog-items.destroy');

    /*
    * Form ↔ group bindings. Same reasoning as the catalog identifiers above:
    * whether a group can open a form is the difference between a working
    * intake and a 403 on its first step, and it was only settable through the
    * SSO-gated settings page — so nothing could check or fix it on a deployed
    * environment.
    */
    Route::get('form-eligibility', [Api\FormEligibilityController::class, 'index'])
        ->name('api.form-eligibility.index');

    Route::match(['put', 'patch'], 'form-eligibility/{slug}', [Api\FormEligibilityController::class, 'update'])
        ->name('api.form-eligibility.update');

    /*
    * Requisitions — the PO builder without the browser, so a basket can be
    * assembled headlessly and finished in the UI (or the other way round).
    * `options` and `catalog` come first so neither binds as {requisition}.
    */
    Route::get('requisitions/options', [Api\RequisitionsController::class, 'options'])
        ->name('api.requisitions.options');

    Route::get('requisitions/catalog', [Api\RequisitionsController::class, 'catalog'])
        ->name('api.requisitions.catalog');

    Route::get('requisitions', [Api\RequisitionsController::class, 'index'])
        ->name('api.requisitions.index');

    Route::post('requisitions', [Api\RequisitionsController::class, 'store'])
        ->name('api.requisitions.store');

    Route::get('requisitions/{requisition}', [Api\RequisitionsController::class, 'show'])
        ->name('api.requisitions.show');

    Route::match(['put', 'patch'], 'requisitions/{requisition}', [Api\RequisitionsController::class, 'update'])
        ->name('api.requisitions.update');

    Route::post('requisitions/{requisition}/promote', [Api\RequisitionsController::class, 'promote'])
        ->name('api.requisitions.promote');

    Route::delete('requisitions/{requisition}', [Api\RequisitionsController::class, 'destroy'])
        ->name('api.requisitions.destroy');

    // The approval queue, without a browser session: what is waiting on a
    // decision, and the decision itself. Same service the web queue calls,
    // so the two doors cannot drift.
    Route::get('store-orders', [Api\StoreOrdersController::class, 'index'])
        ->name('api.store-orders.index');
    Route::post('store-orders', [Api\StoreOrdersController::class, 'store'])
        ->name('api.store-orders.store');
    Route::patch('store-orders/{order}', [Api\StoreOrdersController::class, 'revise'])
        ->name('api.store-orders.revise');
    Route::post('store-orders/{order}/decide', [Api\StoreOrdersController::class, 'decide'])
        ->name('api.store-orders.decide');
    Route::post('store-orders/attach', [Api\StoreOrdersController::class, 'attach'])
        ->name('api.store-orders.attach');
    Route::post('store-orders/{order}/funding', [Api\StoreOrdersController::class, 'funding'])
        ->name('api.store-orders.funding');
    Route::post('store-orders/vendor-order', [Api\StoreOrdersController::class, 'vendorOrder'])
        ->name('api.store-orders.vendor-order');
    Route::get('email-logs', [Api\EmailLogsController::class, 'index'])
        ->name('api.email-logs.index');
    Route::post('email-logs/import', [Api\EmailLogsController::class, 'import'])
        ->name('api.email-logs.import');
    Route::post('store-orders/send-vendor', [Api\StoreOrdersController::class, 'sendVendor'])
        ->name('api.store-orders.send-vendor');

    // Shipment facts from the vendor's webhook (cdw-orders-listener):
    // tracking + serials land on the store order and the requester gets
    // the shipped/arrived email.
    Route::post('store-orders/{order}/quote', [Api\StoreOrdersController::class, 'quote'])
        ->name('api.store-orders.quote');
    Route::post('store-orders/{order}/shipment', [Api\StoreOrdersController::class, 'shipment'])
        ->name('api.store-orders.shipment');

    Route::get('workflow-observations/catalog-items', [Api\WorkflowObservationsController::class, 'catalogItems'])
        ->name('api.workflow-observations.catalog-items');
    Route::get('workflow-observations/purchase-orders', [Api\WorkflowObservationsController::class, 'purchaseOrders'])
        ->name('api.workflow-observations.purchase-orders');
    Route::get('workflow-observations/orders', [Api\WorkflowObservationsController::class, 'orders'])
        ->name('api.workflow-observations.orders');
    Route::get('workflow-observations/order-lines', [Api\WorkflowObservationsController::class, 'orderLines'])
        ->name('api.workflow-observations.order-lines');
    Route::get('workflow-observations/order-invoices', [Api\WorkflowObservationsController::class, 'orderInvoices'])
        ->name('api.workflow-observations.order-invoices');
    Route::get('workflow-observations/order-shipments', [Api\WorkflowObservationsController::class, 'orderShipments'])
        ->name('api.workflow-observations.order-shipments');
    Route::get('workflow-observations/leases', [Api\WorkflowObservationsController::class, 'leases'])
        ->name('api.workflow-observations.leases');
    Route::get('workflow-observations/user-agreements', [Api\WorkflowObservationsController::class, 'userAgreements'])
        ->name('api.workflow-observations.user-agreements');
    Route::get('workflow-observations/exhibit-projects', [Api\WorkflowObservationsController::class, 'exhibitProjects'])
        ->name('api.workflow-observations.exhibit-projects');
    Route::get('workflow-observations/consumable-transactions', [Api\WorkflowObservationsController::class, 'consumableTransactions'])
        ->name('api.workflow-observations.consumable-transactions');
    Route::get('workflow-observations/contract-assets', [Api\WorkflowObservationsController::class, 'contractAssets'])
        ->name('api.workflow-observations.contract-assets');
    Route::get('workflow-observations/contract-serials', [Api\WorkflowObservationsController::class, 'contractSerials'])
        ->name('api.workflow-observations.contract-serials');
    Route::get('workflow-observations/contract-attributes', [Api\WorkflowObservationsController::class, 'contractAttributes'])
        ->name('api.workflow-observations.contract-attributes');
    Route::get('workflow-observations/license-seats', [Api\WorkflowObservationsController::class, 'licenseSeats'])
        ->name('api.workflow-observations.license-seats');
    Route::get('workflow-observations/{family}', [Api\WorkflowObservationsController::class, 'records'])
        ->whereIn('family', Api\WorkflowObservationsController::recordFamilies())
        ->name('api.workflow-observations.records');

    // Exhibit project CSV backfill — token-authed, drives the multi-year
    // historical import without an SSO session.
    Route::post('exhibit/import', [Api\ExhibitImportController::class, 'import'])
        ->name('api.exhibit.import');

    // The exhibit student-email templates and the exhibit catalogs, with
    // the same Order-policy gates as their pages.
    Route::get('exhibit/email-templates', [Api\ExhibitEmailTemplatesController::class, 'index'])
        ->name('api.exhibit-email-templates.index');
    Route::get('exhibit/email-templates/{template}', [Api\ExhibitEmailTemplatesController::class, 'show'])
        ->name('api.exhibit-email-templates.show');
    Route::patch('exhibit/email-templates/{template}', [Api\ExhibitEmailTemplatesController::class, 'update'])
        ->name('api.exhibit-email-templates.update');

    Route::get('exhibit/config/{catalog}', [Api\ExhibitCatalogController::class, 'index'])
        ->name('api.exhibit-config.index');
    Route::post('exhibit/config/{catalog}', [Api\ExhibitCatalogController::class, 'store'])
        ->name('api.exhibit-config.store');
    Route::get('exhibit/config/{catalog}/{id}', [Api\ExhibitCatalogController::class, 'show'])
        ->whereNumber('id')
        ->name('api.exhibit-config.show');
    Route::patch('exhibit/config/{catalog}/{id}', [Api\ExhibitCatalogController::class, 'update'])
        ->whereNumber('id')
        ->name('api.exhibit-config.update');
    Route::delete('exhibit/config/{catalog}/{id}', [Api\ExhibitCatalogController::class, 'destroy'])
        ->whereNumber('id')
        ->name('api.exhibit-config.destroy');

    /**
     * Labels API routes
     */
    Route::group(['prefix' => 'labels'], function () {
        Route::get('{name}', [Api\LabelsController::class, 'show'])
            ->where('name', '.*')
            ->name('api.labels.show');
        Route::get('', [Api\LabelsController::class, 'index'])
            ->name('api.labels.index');
    });

    /**
     * Licenses API routes
     */
    Route::group(['prefix' => 'licenses'], function () {

        Route::get('selectlist',
            [
                Api\LicensesController::class,
                'selectlist',
            ]
        )->name('api.licenses.selectlist');

        Route::get('{license}/history',
            [
                Api\LicensesController::class,
                'history',
            ]
        )->name('api.licenses.history')->withTrashed();

    });

    Route::resource('licenses',
        Api\LicensesController::class,
        ['names' => [
            'index' => 'api.licenses.index',
            'show' => 'api.licenses.show',
            'update' => 'api.licenses.update',
            'store' => 'api.licenses.store',
            'destroy' => 'api.licenses.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['licenses' => 'license_id'],
        ]
    );

    Route::resource('licenses.seats',
        Api\LicenseSeatsController::class,
        ['names' => [
            'index' => 'api.licenses.seats.index',
            'show' => 'api.licenses.seats.show',
            'update' => 'api.licenses.seats.update',
        ],
            'except' => ['create', 'edit', 'destroy', 'store'],
            'parameters' => ['licenseseat' => 'licenseseat_id'],
        ]
    ); // end license API routes

    /**
     * Contracts API routes
     */
    Route::group(['prefix' => 'contracts'], function () {
        // Upsert-by-tdx-id endpoint that the TDX→Snipe Azure Function
        // calls once per contract per reconciliation run.
        Route::post('upsert',
            [
                Api\ContractsController::class,
                'upsert',
            ]
        )->name('api.contracts.upsert');

        // Select2 picker source for the license create/edit form.
        Route::get('selectlist',
            [
                Api\ContractsController::class,
                'selectlist',
            ]
        )->name('api.contracts.selectlist');
    });

    Route::resource('contracts',
        Api\ContractsController::class,
        ['names' => [
            'index' => 'api.contracts.index',
            'show' => 'api.contracts.show',
            'update' => 'api.contracts.update',
            'store' => 'api.contracts.store',
            'destroy' => 'api.contracts.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['contracts' => 'contract_id'],
        ]
    );

    /**
     * License Models API routes
     */
    Route::resource('license-models',
        Api\LicenseModelsController::class,
        ['names' => [
            'index' => 'api.licensemodels.index',
            'show' => 'api.licensemodels.show',
            'update' => 'api.licensemodels.update',
            'store' => 'api.licensemodels.store',
            'destroy' => 'api.licensemodels.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['license-models' => 'license_model_id'],
        ]
    );

    /**
     * Locations API routes
     */
    Route::group(['prefix' => 'locations'], function () {

        Route::get('selectlist',
            [
                Api\LocationsController::class,
                'selectlist',
            ]
        )->name('api.locations.selectlist');

        // Users within a location
        Route::get('{location}/users',
            [
                Api\LocationsController::class,
                'getDataViewUsers',
            ]
        )->name('api.locations.viewusers');

        // Get list of assets with a default location
        Route::get('{location}/assets',
            [
                Api\LocationsController::class,
                'assets',
            ]
        )->name('api.locations.viewassets');

        // Add a comment here, you moron
        /** Begin assigned routes */
        Route::get('{location}/assigned/assets',
            [
                Api\LocationsController::class,
                'assignedAssets',
            ]
        )->name('api.locations.assigned_assets');

        Route::get('{location}/assigned/accessories',
            [
                Api\LocationsController::class,
                'assignedAccessories',
            ]
        )->name('api.locations.assigned_accessories');

        Route::get('{location}/history',
            [
                Api\LocationsController::class,
                'history',
            ]
        )->name('api.locations.history')->withTrashed();

        /** End assigned routes */
    });

    Route::resource('locations',
        Api\LocationsController::class,
        ['names' => [
            'index' => 'api.locations.index',
            'show' => 'api.locations.show',
            'update' => 'api.locations.update',
            'store' => 'api.locations.store',
            'destroy' => 'api.locations.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['location' => 'location_id'],
        ]
    ); // end locations API routes

    /**
     * Manufacturers API routes
     */
    Route::group(['prefix' => 'manufacturers'], function () {

        Route::get('selectlist',
            [
                Api\ManufacturersController::class,
                'selectlist',
            ]
        )->name('api.manufacturers.selectlist');

        Route::post('{id}/restore',
            [
                Api\ManufacturersController::class,
                'restore',
            ]
        )->name('api.manufacturers.restore');

    });

    Route::resource('manufacturers',
        Api\ManufacturersController::class,
        ['names' => [
            'index' => 'api.manufacturers.index',
            'show' => 'api.manufacturers.show',
            'update' => 'api.manufacturers.update',
            'store' => 'api.manufacturers.store',
            'destroy' => 'api.manufacturers.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['manufacturer' => 'manufacturer_id'],
        ]
    ); // end  manufacturers API routes

    /**
     * Asset models API routes
     */
    Route::group(['prefix' => 'models'], function () {

        Route::get('{model}/history',
            [
                Api\AssetModelsController::class,
                'history',
            ]
        )->name('api.models.history')->withTrashed();

        Route::get('selectlist',
            [
                Api\AssetModelsController::class,
                'selectlist',
            ]
        )->name('api.models.selectlist');

        Route::get('assets',
            [
                Api\AssetModelsController::class,
                'assets',
            ]
        )->name('api.models.assets');

        Route::post('{id}/restore',
            [
                Api\AssetModelsController::class,
                'restore',
            ]
        )->name('api.models.restore');

    });

    Route::resource('models',
        Api\AssetModelsController::class,
        ['names' => [
            'index' => 'api.models.index',
            'show' => 'api.models.show',
            'update' => 'api.models.update',
            'store' => 'api.models.store',
            'destroy' => 'api.models.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['model' => 'model_id'],
        ]
    ); // end asset models API routes

    /**
     * Asset notes API routes
     */
    Route::group(['prefix' => 'notes'], function () {

        Route::post(
            '{asset}/store',
            [
                Api\NotesController::class,
                'store',
            ]
        )->name('api.notes.store');

        Route::get(
            '{asset}/index',
            [
                Api\NotesController::class,
                'index',
            ]
        )->name('api.notes.index');
    }
    ); // end asset notes API routes

    /**
     * Settings API routes
     */
    Route::group(['middleware' => ['auth', 'authorize:superuser'], 'prefix' => 'settings'], function () {

        Route::get('ldaptest',
            [
                Api\SettingsController::class,
                'ldaptest',
            ]
        )->name('api.settings.ldaptest');

        Route::post('purge_barcodes',
            [
                Api\SettingsController::class,
                'purgeBarcodes',
            ]
        )->name('api.settings.purgebarcodes');

        Route::get('login-attempts',
            [
                Api\SettingsController::class,
                'showLoginAttempts',
            ]
        )->name('api.settings.login_attempts');

        Route::post('ldaptestlogin',
            [
                Api\SettingsController::class,
                'ldaptestlogin',
            ]
        )->name('api.settings.ldaptestlogin');

        Route::post('slacktest',
            [
                Api\SettingsController::class,
                'slacktest',
            ]
        )->name('api.settings.slacktest');

        Route::post('mailtest',
            [
                Api\SettingsController::class,
                'ajaxTestEmail',
            ]
        )->name('api.settings.mailtest');

        Route::get('emails', [EmailsController::class, 'apiIndex'])
            ->name('api.settings.emails.index');

        Route::get('emails/{key}', [EmailsController::class, 'apiShow'])
            ->name('api.settings.emails.show');

        Route::patch('emails/{key}', [EmailsController::class, 'apiUpdate'])
            ->name('api.settings.emails.update');

        Route::post('emails/{key}/test', [EmailsController::class, 'apiTest'])
            ->name('api.settings.emails.test');

        Route::get('backups',
            [
                Api\SettingsController::class,
                'listBackups',
            ]
        )->name('api.settings.backups.index');

        Route::post('backups/create',
            [
                Api\SettingsController::class,
                'createBackup',
            ]
        )->name('api.settings.backups.create');

        Route::get('backups/download/latest',
            [
                Api\SettingsController::class,
                'downloadLatestBackup',
            ]
        )->name('api.settings.backups.latest');

        Route::get('backups/download/{file}',
            [
                Api\SettingsController::class,
                'downloadBackup',
            ]
        )->name('api.settings.backups.download');

        // Runtime preferences: business values that used to be literals
        // (fiscal year start, tax rates, status roles).
        Route::get('preferences', [PreferencesController::class, 'apiIndex'])
            ->name('api.settings.preferences.index');

        Route::patch('preferences', [PreferencesController::class, 'apiUpdate'])
            ->name('api.settings.preferences.update');

        Route::delete('preferences/{key}', [PreferencesController::class, 'apiReset'])
            ->name('api.settings.preferences.reset');

        // The settings table itself, one Admin → Settings page at a time.
        // Constrained to the known page names so the fixed routes above
        // (emails, backups, login-attempts…) are never read as a page.
        Route::get('/', [Api\SettingsController::class, 'index'])
            ->name('api.settings.index');

        Route::get('{page}', [Api\SettingsController::class, 'showPage'])
            ->whereIn('page', SettingsPages::names())
            ->name('api.settings.pages.show');

        Route::patch('{page}', [Api\SettingsController::class, 'updatePage'])
            ->whereIn('page', SettingsPages::names())
            ->name('api.settings.pages.update');

    });

    // end settings API

    /**
     * Status labels API routes
     */
    Route::group(['prefix' => 'statuslabels'], function () {

        Route::get('selectlist',
            [
                Api\StatuslabelsController::class,
                'selectlist',
            ]
        )->name('api.statuslabels.selectlist');

        Route::get('assets/name',
            [
                Api\StatuslabelsController::class,
                'getAssetCountByStatuslabel',
            ]
        )->name('api.statuslabels.assets.byname');

        Route::get('assets/type',
            [
                Api\StatuslabelsController::class,
                'getAssetCountByMetaStatus',
            ]
        )->name('api.statuslabels.assets.bytype');

        Route::get('{id}/assetlist',
            [
                Api\StatuslabelsController::class,
                'assets',
            ]
        )->name('api.statuslabels.assets');

        Route::get('{statuslabel}/deployable',
            [
                Api\StatuslabelsController::class,
                'checkIfDeployable',
            ]
        )->name('api.statuslabels.deployable');

        Route::get('selectlist',
            [
                Api\StatuslabelsController::class,
                'selectlist',
            ]
        )->name('api.statuslabels.selectlist');

    });

    Route::resource('statuslabels',
        Api\StatuslabelsController::class,
        ['names' => [
            'index' => 'api.statuslabels.index',
            'show' => 'api.statuslabels.show',
            'update' => 'api.statuslabels.update',
            'store' => 'api.statuslabels.store',
            'destroy' => 'api.statuslabels.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['statuslabel' => 'statuslabel_id'],
        ]
    ); // end status labels API routes

    /**
     * Suppliers API routes
     */
    Route::group(['prefix' => 'suppliers'], function () {

        Route::get('selectlist',
            [
                Api\SuppliersController::class,
                'selectlist',
            ]
        )->name('api.suppliers.selectlist');

    });

    Route::resource('suppliers',
        Api\SuppliersController::class,
        ['names' => [
            'index' => 'api.suppliers.index',
            'show' => 'api.suppliers.show',
            'update' => 'api.suppliers.update',
            'store' => 'api.suppliers.store',
            'destroy' => 'api.suppliers.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['supplier' => 'supplier_id'],
        ]
    ); // end suppliers API routes

    /**
     * Orders API routes
     */
    Route::post('orders/ingest',
        [Api\OrdersController::class, 'ingest']
    )->name('api.orders.ingest');

    /**
     * CSI mirror ingest — the csi-poller function POSTs normalized CSI
     * lease/schedule/asset/invoice batches here for the reconciliation engine.
     */
    // The vendor accounts and the lease cadence, editable — both were
    // constants, so a new account number or a new schedule pair meant a
    // deploy for a fact that moves on the vendor's timetable.
    Route::get('procurement/supplier-accounts', [Api\ProcurementConfigController::class, 'accounts'])
        ->name('api.procurement.accounts');
    Route::put('procurement/supplier-accounts/{key}', [Api\ProcurementConfigController::class, 'saveAccount'])
        ->name('api.procurement.accounts.save');
    Route::get('procurement/lease-cadence', [Api\ProcurementConfigController::class, 'cadence'])
        ->name('api.procurement.cadence');
    Route::put('procurement/lease-cadence', [Api\ProcurementConfigController::class, 'saveCadence'])
        ->name('api.procurement.cadence.save');

    // Post the procurement digest now instead of at its weekday time.
    Route::post('procurement/actions-digest', [Api\ProcurementDigestController::class, 'run'])
        ->name('api.procurement.actions-digest');

    // Who may decide store orders — superuser only, as on the procurement page.
    Route::get('procurement/approvers', [Api\StoreApproversController::class, 'index'])
        ->name('api.procurement.approvers.index');
    Route::post('procurement/approvers', [Api\StoreApproversController::class, 'store'])
        ->name('api.procurement.approvers.store');
    Route::delete('procurement/approvers/{user}', [Api\StoreApproversController::class, 'destroy'])
        ->whereNumber('user')
        ->name('api.procurement.approvers.destroy');

    // The mirror, and the pair open for ordering. They disagree by design
    // — see CsiSchedulesController — so both are reported together.
    Route::get('csi/schedules', [Api\CsiSchedulesController::class, 'index'])
        ->name('api.csi.schedules');

    Route::post('csi/snapshot',
        [Api\CsiController::class, 'snapshot']
    )->name('api.csi.snapshot');

    /**
     * Lease document intake — POST a signed schedule agreement, certificate
     * of acceptance, or Exhibit A draft; parse-only by default, commit=1
     * writes schedules/contracts through the shared intake service.
     */
    Route::post('lease-documents',
        [Api\LeaseDocumentsController::class, 'store']
    )->name('api.lease-documents.store');

    // Placing the order, and recording what the vendor says back — the same
    // two moves as the order page, for whatever has no browser: a script that
    // just raised the order, or an agent answering the reps' quote.
    // Receiving over the API, because the browser form only ever suited a
    // shipment arriving today — not the backlog of orders delivered long ago
    // and never ticked off.
    Route::post('orders/{order_id}/shipments/{shipment_id}/receive', [Api\OrdersController::class, 'receiveShipment'])
        ->name('api.orders.shipments.receive');

    // The board and the allocation page. Registered before the resource so
    // "board" and "unmatched" never bind as an {order_id}.
    Route::get('orders/board', [Api\OrdersBoardController::class, 'index'])
        ->name('api.orders.board');
    Route::get('orders/unmatched', [Api\OrdersBoardController::class, 'unmatched'])
        ->name('api.orders.unmatched');
    Route::post('orders/allocate', [Api\OrdersBoardController::class, 'allocate'])
        ->name('api.orders.allocate');

    Route::post('orders/{order_id}/receive', [Api\OrdersController::class, 'receive'])
        ->name('api.orders.receive');

    // Linking an order to the purchase order it was raised under, and an
    // invoice's approval to pay — reconciliation against the accounting
    // system needs both, and neither had a path outside the browser.
    Route::patch('orders/{order_id}/purchase-order', [Api\OrdersController::class, 'purchaseOrder'])
        ->name('api.orders.purchase-order');
    // The vendor's order number, which becomes the order's address. The
    // vendor-response step records it too, but also accepts the quote; this
    // only sets the number, or clears it with null.
    Route::patch('orders/{order_id}/vendor-order', [Api\OrdersController::class, 'vendorOrder'])
        ->name('api.orders.vendor-order');
    Route::patch('order-invoices/{invoice_id}/approval', [Api\OrderInvoicesController::class, 'approval'])
        ->whereNumber('invoice_id')
        ->name('api.order-invoices.approval');
    // Every invoice, for the invoices list and the procurement hub; and where
    // one stands in accounts payable, as the finance system reports it.
    Route::get('order-invoices', [Api\OrderInvoicesController::class, 'index'])
        ->name('api.order-invoices.index');
    Route::patch('order-invoices/{invoice_id}/payment', [Api\OrderInvoicesController::class, 'payment'])
        ->whereNumber('invoice_id')
        ->name('api.order-invoices.payment');

    Route::post('orders/{order_id}/send-vendor', [Api\OrdersController::class, 'sendVendor'])
        ->name('api.orders.send-vendor');
    Route::post('orders/{order_id}/vendor-response', [Api\OrdersController::class, 'vendorResponse'])
        ->name('api.orders.vendor-response');

    // Asking the vendor where an order is — one order, or several at once,
    // with a dry read of who it would reach. Bulk is registered first so
    // "eta-request" never binds as an {order_id}.
    Route::post('orders/eta-request', [Api\OrdersController::class, 'etaRequestBulk'])
        ->name('api.orders.eta-request.bulk');
    Route::get('orders/{order_id}/eta-request', [Api\OrdersController::class, 'etaRequestPreview'])
        ->name('api.orders.eta-request.preview');
    Route::post('orders/{order_id}/eta-request', [Api\OrdersController::class, 'etaRequest'])
        ->name('api.orders.eta-request');

    // Removing a line the vendor webhook should not have written. The order
    // page can do this, but only from a browser; a bad unattended ingest
    // needs an unattended way back out.
    Route::delete('orders/{order_id}/items/{item_id}', [Api\OrdersController::class, 'destroyItem'])
        ->name('api.orders.items.destroy');

    Route::resource('orders',
        Api\OrdersController::class,
        ['names' => [
            'index' => 'api.orders.index',
            'show' => 'api.orders.show',
        ],
            'only' => ['index', 'show'],
            'parameters' => ['order' => 'order_id'],
        ]
    ); // end orders API routes

    /**
     * Purchase Orders API routes
     */
    // Raise the order and provision the devices a purchase order should
    // already have. An endpoint because the app runs in a container with no
    // shell to run artisan in.
    Route::post('purchase-orders/{purchase_order_id}/provision', [Api\PurchaseOrdersController::class, 'provision'])
        ->name('api.purchase-orders.provision');

    // A purchase order is a budget; the orders under it are what the vendor is
    // sent, one per wave. Raise one from catalog rows and quantities.
    Route::post('purchase-orders/{purchase_order_id}/orders', [Api\OrdersController::class, 'raise'])
        ->name('api.purchase-orders.orders.raise');

    Route::resource('purchase-orders',
        Api\PurchaseOrdersController::class,
        ['names' => [
            'index' => 'api.purchase-orders.index',
            'store' => 'api.purchase-orders.store',
            'show' => 'api.purchase-orders.show',
        ],
            'only' => ['index', 'store', 'show'],
            'parameters' => ['purchase-orders' => 'purchase_order_id'],
        ]
    ); // end purchase orders API routes

    /**
     * Lease Decisions API routes
     */
    Route::resource('lease-decisions',
        Api\LeaseDecisionsController::class,
        ['names' => [
            'index' => 'api.lease-decisions.index',
            'show' => 'api.lease-decisions.show',
            'store' => 'api.lease-decisions.store',
            'update' => 'api.lease-decisions.update',
            'destroy' => 'api.lease-decisions.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['lease-decisions' => 'lease_decision_id'],
        ]
    ); // end lease decisions API routes

    /**
     * The capital request — the year's envelope, lines and paper as data,
     * and the New Ask lines that shape it, so planning runs without the
     * page or the database. Same gates as /procurement/capital.
     */
    Route::get('procurement/capital', [Api\CapitalRequestController::class, 'show'])
        ->name('api.procurement.capital');
    Route::get('procurement/capital/lines', [Api\CapitalRequestController::class, 'linesIndex'])
        ->name('api.procurement.capital.lines.index');
    Route::post('procurement/capital/lines', [Api\CapitalRequestController::class, 'linesStore'])
        ->name('api.procurement.capital.lines.store');
    Route::get('procurement/capital/lines/{line}', [Api\CapitalRequestController::class, 'linesShow'])
        ->whereNumber('line')
        ->name('api.procurement.capital.lines.show');
    Route::match(['put', 'patch'], 'procurement/capital/lines/{line}', [Api\CapitalRequestController::class, 'linesUpdate'])
        ->whereNumber('line')
        ->name('api.procurement.capital.lines.update');
    Route::delete('procurement/capital/lines/{line}', [Api\CapitalRequestController::class, 'linesDestroy'])
        ->whereNumber('line')
        ->name('api.procurement.capital.lines.destroy');

    /**
     * User Agreements API routes
     */
    Route::group(['prefix' => 'user-agreements'], function () {
        // Reconciler must be declared BEFORE the `{userAgreement}/...`
        // routes — otherwise the `reconcile` literal gets bound as a
        // userAgreement id by the route model binder.
        Route::post('reconcile',
            [Api\UserAgreementsController::class, 'reconcile']
        )->name('api.user-agreements.reconcile');

        Route::post('link-assets-to-contracts',
            [Api\UserAgreementsController::class, 'linkAssetsToContracts']
        )->name('api.user-agreements.link-assets-to-contracts');

        Route::post('{userAgreement}/cancel', [Api\UserAgreementsController::class, 'cancel'])
            ->name('api.user-agreements.cancel');

        Route::post('{userAgreement}/send-pickup-instructions', [Api\UserAgreementsController::class, 'sendPickupInstructions'])
            ->name('api.user-agreements.send-pickup-instructions');

        Route::post('{userAgreement}/send-for-signature',
            [Api\UserAgreementsController::class, 'sendForSignature']
        )->name('api.user-agreements.send-for-signature');

        Route::post('{userAgreement}/pregen-pdf',
            [Api\UserAgreementsController::class, 'pregenPdf']
        )->name('api.user-agreements.pregen-pdf');

        Route::get('{userAgreement}/pdf',
            [Api\UserAgreementsController::class, 'downloadPdf']
        )->name('api.user-agreements.pdf');
    });

    Route::resource('user-agreements',
        Api\UserAgreementsController::class,
        ['names' => [
            'index' => 'api.user-agreements.index',
            'show' => 'api.user-agreements.show',
            'store' => 'api.user-agreements.store',
            'update' => 'api.user-agreements.update',
            'destroy' => 'api.user-agreements.destroy',
        ],
            'except' => ['create', 'edit'],
        ]
    ); // end user agreements API routes

    /**
     * Users API routes
     */
    Route::group(['prefix' => 'users'], function () {

        Route::get('{user}/history',
            [
                Api\UsersController::class,
                'history',
            ]
        )->name('api.users.history')->withTrashed();

        Route::get('selectlist',
            [
                Api\UsersController::class,
                'selectlist',
            ]
        )->name('api.users.selectlist');

        Route::post('ldapsync',
            [
                Api\UsersController::class,
                'syncLdapUsers',
            ]
        )->name('api.users.ldapsync');

        Route::post('two_factor_reset',
            [
                Api\UsersController::class,
                'postTwoFactorReset',
            ]
        )->name('api.users.two_factor_reset');

        Route::get('me',
            [
                Api\UsersController::class,
                'getCurrentUserInfo',
            ]
        )->name('api.users.me');

        Route::get('{user}/eulas',
            [
                Api\UsersController::class,
                'eulas',
            ]
        )->name('api.user.eulas');

        Route::get('list/{status?}',
            [
                Api\UsersController::class,
                'getDatatable',
            ]
        )->name('api.users.list');

        Route::get('{user}/assets',
            [
                Api\UsersController::class,
                'assets',
            ]
        )->name('api.users.assetlist');

        Route::post('{user}/email',
            [
                Api\UsersController::class,
                'emailAssetList',
            ]
        )->name('api.users.email_assets');

        Route::get('{user}/accessories',
            [
                Api\UsersController::class,
                'accessories',
            ]
        )->name('api.users.accessorieslist');

        Route::get('{user}/licenses',
            [
                Api\UsersController::class,
                'licenses',
            ]
        )->name('api.users.licenselist');

        Route::post('{user}/restore',
            [
                Api\UsersController::class,
                'restore',
            ]
        )->name('api.users.restore');

    });

    Route::resource('users',
        Api\UsersController::class,
        ['names' => [
            'index' => 'api.users.index',
            'show' => 'api.users.show',
            'store' => 'api.users.store',
            'update' => 'api.users.update',
            'destroy' => 'api.users.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['user' => 'user_id'],
        ]
    ); // end users API routes

    /**
     * Kits API routes
     */
    Route::resource('kits',
        Api\PredefinedKitsController::class,
        ['names' => [
            'index' => 'api.kits.index',
            'show' => 'api.kits.show',
            'update' => 'api.kits.update',
            'store' => 'api.kits.store',
            'destroy' => 'api.kits.destroy',
        ],
            'except' => ['create', 'edit'],
            'parameters' => ['kit' => 'kit_id'],
        ]
    ); // end kits API routes

    Route::group(['prefix' => 'kits/{kit_id}'], function () {

        // kit licenses
        Route::get('licenses',
            [
                Api\PredefinedKitsController::class,
                'indexLicenses',
            ]
        )->name('api.kits.licenses.index');

        Route::post('licenses',
            [
                Api\PredefinedKitsController::class,
                'storeLicense',
            ]
        )->name('api.kits.licenses.store');

        Route::put('licenses/{license_id}',
            [
                Api\PredefinedKitsController::class,
                'updateLicense',
            ]
        )->name('api.kits.licenses.update');

        Route::delete('licenses/{license_id}',
            [
                Api\PredefinedKitsController::class,
                'detachLicense',
            ]
        )->name('api.kits.licenses.destroy');

        // kit models
        Route::get('models',
            [
                Api\PredefinedKitsController::class,
                'indexModels',
            ]
        )->name('api.kits.models.index');

        Route::post('models',
            [
                Api\PredefinedKitsController::class,
                'storeModel',
            ]
        )->name('api.kits.models.store');

        Route::put('models/{model_id}',
            [
                Api\PredefinedKitsController::class,
                'updateModels',
            ]
        )->name('api.kits.models.update');

        Route::delete('models/{model_id}',
            [
                Api\PredefinedKitsController::class,
                'detachModels',
            ]
        )->name('api.kits.models.destroy');

        // kit accessories
        Route::get('accessories',
            [
                Api\PredefinedKitsController::class,
                'indexAccessories',
            ]
        )->name('api.kits.accessories.index');

        Route::post('accessories',
            [
                Api\PredefinedKitsController::class,
                'storeAccessory',
            ]
        )->name('api.kits.accessories.store');

        Route::put('accessories/{accessory_id}',
            [
                Api\PredefinedKitsController::class,
                'updateAccessory',
            ]
        )->name('api.kits.accessories.update');

        Route::delete('accessories/{accessory_id}',
            [
                Api\PredefinedKitsController::class,
                'detachAccessory',
            ]
        )->name('api.kits.accessories.destroy');

        // kit consumables
        Route::get('consumables',
            [
                Api\PredefinedKitsController::class,
                'indexConsumables',
            ]
        )->name('api.kits.consumables.index');

        Route::post('consumables',
            [
                Api\PredefinedKitsController::class,
                'storeConsumable',
            ]
        )->name('api.kits.consumables.store');

        Route::put('consumables/{consumable_id}',
            [
                Api\PredefinedKitsController::class,
                'updateConsumable',
            ]
        )->name('api.kits.consumables.update');

        Route::delete('consumables/{consumable_id}',
            [
                Api\PredefinedKitsController::class,
                'detachConsumable',
            ]
        )->name('api.kits.consumables.destroy');

    }); // end consumable routes

    /**
     * Reports API routes
     */
    Route::group(['prefix' => 'reports'], function () {

        Route::get('activity',
            [
                Api\ReportsController::class,
                'index',
            ]
        )->name('api.activity.index');
    }); // end reports api routes

    /**
     * Version API routes
     */
    Route::get('/version', function () {
        return response()->json(
            [
                'version' => config('version.app_version'),
                'build_version' => config('version.build_version'),
                'hash_version' => config('version.hash_version'),
                'full_version' => config('version.full_app_version'),
            ]
        );
    }); // end version api routes

    Route::fallback(function () {
        return response()->json(
            [
                'status' => 'error',
                'message' => '404 endpoint not found. Please check the API reference at https://snipe-it.readme.io/reference to find a valid API endpoint.',
                'payload' => null,
            ], 404);
    }); // end fallback routes

    /**
     * Generate label routes
     */
    Route::post('hardware/labels', [
        Api\AssetsController::class,
        'getLabels',
    ])->name('api.assets.labels');
    // end generate label routes

    /**
     * Uploaded files API routes
     */

    // List files
    Route::get('{object_type}/{id}/files',
        [
            Api\UploadedFilesController::class,
            'index',
        ]
    )->name('api.files.index')
        ->where(['object_type' => 'accessories|audits|assets|components|consumables|hardware|licenses|locations|maintenances|models|suppliers|users|companies|departments|contracts|purchase-orders|lease-schedules']);

    // Get a file
    Route::get('{object_type}/{id}/files/{file_id}',
        [
            Api\UploadedFilesController::class,
            'show',
        ]
    )->name('api.files.show')
        ->where(['object_type' => 'accessories|audits|assets|components|consumables|hardware|licenses|locations|maintenances|models|suppliers|users|companies|departments|contracts|purchase-orders|lease-schedules']);

    // Upload files(s)
    Route::post('{object_type}/{id}/files',
        [
            Api\UploadedFilesController::class,
            'store',
        ]
    )->name('api.files.store')
        ->where(['object_type' => 'accessories|audits|assets|components|consumables|hardware|licenses|locations|maintenances|models|suppliers|users|companies|departments|contracts|purchase-orders|lease-schedules']);

    // Delete files(s)
    Route::delete('{object_type}/{id}/files/{file_id}/delete',
        [
            Api\UploadedFilesController::class,
            'destroy',
        ]
    )->name('api.files.destroy')
        ->where(['object_type' => 'accessories|assets|components|consumables|hardware|licenses|locations|maintenances|models|suppliers|users|companies|departments|contracts']);

}); // end API routes
