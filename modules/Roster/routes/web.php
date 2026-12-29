<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Middleware\EnsureHqConsole;
use Modules\Core\Http\Middleware\EnsureTenantWorkspace;
use Modules\Roster\Http\BrokerageLicencesController;
use Modules\Roster\Http\HqLicenceDataController;
use Modules\Roster\Http\LicenceNameController;
use Modules\Roster\Http\MlsIdsController;
use Modules\Roster\Http\RosterController;

// Name check: the name on a license, for the sign-up and join forms (any host; public records; rate limited).
Route::get('licence-name', LicenceNameController::class)->middleware(['web', 'throttle:30,1'])->name('licence.name');

Route::middleware(['web', EnsureTenantWorkspace::class, 'auth'])->prefix('roster')->name('roster.')->group(function (): void {
    Route::get('/', [RosterController::class, 'index'])->name('index');
    Route::post('settings', [RosterController::class, 'settings'])->middleware('password.confirm')->name('settings');
    Route::post('deals/{deal}/override', [RosterController::class, 'override'])->middleware('password.confirm')->name('override');
    Route::post('credentials/{credential}/verify', [RosterController::class, 'verify'])->name('verify');
    Route::get('documents/{document}', [RosterController::class, 'download'])->name('download');
    Route::post('agreements', [RosterController::class, 'publishAgreement'])->name('agreements.publish');
    Route::post('agreements/{kind}/sign', [RosterController::class, 'sign'])->whereIn('kind', ['agreement', 'policy'])->middleware('throttle:10,1')->name('agreements.sign');
    Route::post('tasks/{task}', [RosterController::class, 'markTask'])->whereNumber('task')->name('tasks.mark');
    Route::post('me/requests', [RosterController::class, 'submitRequest'])->middleware('throttle:10,1')->name('requests.submit');
    Route::post('requests/{update}/decide', [RosterController::class, 'decideRequest'])->name('requests.decide');
    Route::post('ce/rules', [RosterController::class, 'ceRule'])->name('ce.rule');
    Route::post('ce/courses/{course}/remove', [RosterController::class, 'ceRemove'])->name('ce.remove');
    Route::post('credentials/{credential}/check', [RosterController::class, 'check'])->middleware('throttle:30,1')->name('check');
    Route::get('export.csv', [RosterController::class, 'export'])->middleware(['password.confirm', 'throttle:10,1'])->name('export'); // SEC1: everyone's details
    Route::get('licenses', [RosterController::class, 'expiries'])->name('expiries');
    Route::get('licenses.csv', [RosterController::class, 'expiriesCsv'])->middleware('throttle:20,1')->name('expiries.csv');
    // ML1: MLS IDs found in the MLS feed (before the catch-all {agent} routes).
    Route::get('mls-ids', [MlsIdsController::class, 'index'])->name('mls-ids');
    Route::post('mls-ids/scan', [MlsIdsController::class, 'scan'])->middleware('throttle:6,1')->name('mls-ids.scan');
    Route::post('mls-ids/typed', [MlsIdsController::class, 'typed'])->middleware('throttle:10,1')->name('mls-ids.typed');
    Route::post('mls-ids/{match}/decide', [MlsIdsController::class, 'decide'])->middleware('throttle:20,1')->name('mls-ids.decide');
    Route::post('mls-ids/{match}/assign', [MlsIdsController::class, 'assign'])->middleware('throttle:30,1')->name('mls-ids.assign');
    Route::get('{agent}', [RosterController::class, 'show'])->name('show');
    Route::post('{agent}/ce', [RosterController::class, 'ceLog'])->middleware('throttle:30,1')->name('ce.log');
    Route::post('{agent}/flows', [RosterController::class, 'startFlow'])->name('flows.start');
    Route::post('{agent}/handover', [RosterController::class, 'handOver'])->middleware('throttle:10,1')->name('handover'); // Story 12
    Route::post('{agent}/flows/{kind}/cancel', [RosterController::class, 'cancelFlow'])->name('flows.cancel');
    Route::post('{agent}/flows/{kind}/complete', [RosterController::class, 'completeFlow'])->middleware('password.confirm')->name('flows.complete');
    Route::post('{agent}/credentials', [RosterController::class, 'add'])->name('add');
    Route::post('{agent}/fields', [RosterController::class, 'saveFields'])->name('fields');
    Route::post('{agent}/documents', [RosterController::class, 'upload'])->middleware('throttle:30,1')->name('upload');
});

Route::middleware(['web', EnsureTenantWorkspace::class, 'auth'])->get('directory', [RosterController::class, 'directory'])->name('directory');

// LV2: the brokerage's own licences (owners), and HQ's check by hand.
Route::middleware(['web', EnsureTenantWorkspace::class, 'auth'])->prefix('settings/licences')->name('settings.licences')->group(function (): void {
    Route::get('/', [BrokerageLicencesController::class, 'index']);
    Route::post('/', [BrokerageLicencesController::class, 'add'])->middleware('throttle:20,1')->name('.add');
    Route::get('check', [BrokerageLicencesController::class, 'check'])->middleware('throttle:30,1')->name('.check');
    Route::post('{licence}/remove', [BrokerageLicencesController::class, 'remove'])->whereNumber('licence')->middleware('password.confirm')->name('.remove');
});

// B3: HQ › License data: each state's list of licensees (downloaded daily, or uploaded by HQ).
Route::middleware(['web', EnsureHqConsole::class, 'auth', 'can:hq.tenants.manage'])->prefix('hq/licence-data')->name('hq.licence-data.')->group(function (): void {
    Route::get('/', [HqLicenceDataController::class, 'index'])->name('index');
    Route::post('/', [HqLicenceDataController::class, 'upload'])->middleware('throttle:10,1')->name('upload');
});
