<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Middleware\EnsureHqConsole;
use Modules\Core\Http\Middleware\EnsureTenantWorkspace;
use Modules\Team\Http\ChatController;
use Modules\Team\Http\HelpController;
use Modules\Team\Http\HqGuidesController;
use Modules\Team\Http\HqSupportController;
use Modules\Team\Http\IdeasController;
use Modules\Team\Http\ProfileFinishController;

// Team chat (CH1, specs/team/01).
Route::middleware(['web', EnsureTenantWorkspace::class, 'auth'])->prefix('chat')->name('team.chat.')->group(function (): void {
    Route::get('/', [ChatController::class, 'index'])->name('index');
    Route::post('direct', [ChatController::class, 'direct'])->middleware('throttle:30,1')->name('direct');
    Route::post('groups', [ChatController::class, 'group'])->middleware('throttle:20,1')->name('group');
    Route::get('{channel}/messages', [ChatController::class, 'poll'])->middleware('throttle:120,1')->name('poll');
    Route::post('{channel}/messages', [ChatController::class, 'post'])->middleware('throttle:60,1')->name('post');
    Route::post('{channel}/members', [ChatController::class, 'members'])->name('members');
    Route::patch('messages/{message}', [ChatController::class, 'edit'])->whereNumber('message')->name('edit');
    Route::post('messages/{message}/hide', [ChatController::class, 'hide'])->whereNumber('message')->name('hide');
});

// The help centre and support requests.
Route::middleware(['web', EnsureTenantWorkspace::class, 'auth'])->prefix('help')->name('team.help.')->group(function (): void {
    Route::get('/', [HelpController::class, 'index'])->name('index');
    Route::post('ask', [HelpController::class, 'ask'])->middleware('throttle:10,1')->name('ask');
    Route::get('page', [HelpController::class, 'page'])->name('page'); // SX5: "Help me"
    Route::get('guides/videos', [HelpController::class, 'guideVideos'])->name('guides.videos'); // MN3
    Route::post('guides/seen', [HelpController::class, 'guideSeen'])->middleware('throttle:60,1')->name('guides.seen'); // MN3
    Route::post('callback', [HelpController::class, 'callback'])->middleware('throttle:3,60')->name('callback');
    Route::post('switch-on', [HelpController::class, 'switchOn'])->middleware('throttle:10,60')->name('switch-on'); // PG4
    Route::post('switch-on/{ticket}', [HelpController::class, 'decideSwitchOn'])->where('ticket', '[0-9A-HJKMNP-TV-Z]{26}')->middleware('throttle:30,1')->name('switch-on.decide'); // Cory decision 2
    Route::post('concierge', [HelpController::class, 'concierge'])->middleware('throttle:5,60')->name('concierge'); // SX6
    Route::get('{slug}/print', [HelpController::class, 'print'])->where('slug', '[a-z0-9-]{2,80}')->name('print');
    Route::post('requests/{ticket}/close', [HelpController::class, 'close'])->where('ticket', '[0-9A-HJKMNP-TV-Z]{26}')->name('close');
    Route::get('{slug}', [HelpController::class, 'article'])->where('slug', '[a-z0-9-]{2,80}')->name('article');
    Route::post('{slug}/feedback', [HelpController::class, 'feedback'])->where('slug', '[a-z0-9-]{2,80}')->middleware('throttle:30,1')->name('feedback');
});

Route::middleware(['web', EnsureHqConsole::class, 'auth', 'can:hq.tenants.manage'])->prefix('hq/support')->name('hq.support.')->group(function (): void {
    Route::get('/', [HqSupportController::class, 'index'])->name('index');
    Route::get('videos', [HqSupportController::class, 'videos'])->name('videos'); // SX5: 60-second video per page
    Route::post('videos', [HqSupportController::class, 'setVideo'])->name('videos.set');
    Route::get('{ticket}/file', [HqSupportController::class, 'file'])->where('ticket', '[0-9A-HJKMNP-TV-Z]{26}')->middleware('throttle:30,1')->name('file'); // SX6
    Route::post('{ticket}', [HqSupportController::class, 'reply'])->where('ticket', '[0-9A-HJKMNP-TV-Z]{26}')->name('reply');
});

// HQ4: the HQ console's menu guides (lesson videos, and closing a guide so it stops opening by itself).
Route::middleware(['web', EnsureHqConsole::class, 'auth', 'can:hq.tenants.manage'])->prefix('hq/guides')->name('hq.guides.')->group(function (): void {
    Route::get('videos', [HqGuidesController::class, 'videos'])->name('videos');
    Route::post('seen', [HqGuidesController::class, 'seen'])->middleware('throttle:60,1')->name('seen');
});

// Owner's request (Dec 2026): ideas from brokers, staff and agents; HQ groups, plans and releases them.
Route::middleware(['web', EnsureTenantWorkspace::class, 'auth'])->prefix('ideas')->name('team.ideas.')->group(function (): void {
    Route::get('/', [IdeasController::class, 'index'])->name('index');
    Route::post('/', [IdeasController::class, 'store'])->middleware('throttle:10,60')->name('store');
    Route::post('{idea}/vote', [IdeasController::class, 'vote'])->where('idea', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->middleware('throttle:60,1')->name('vote');
});
Route::middleware(['web', EnsureHqConsole::class, 'auth', 'can:hq.tenants.manage'])->prefix('hq/ideas')->name('hq.ideas.')->group(function (): void {
    Route::get('/', [IdeasController::class, 'hq'])->name('index');
    Route::get('export.csv', [IdeasController::class, 'hqExport'])->middleware('throttle:20,1')->name('export');
    Route::post('settings', [IdeasController::class, 'hqSettings'])->name('settings');
    Route::post('{idea}', [IdeasController::class, 'hqUpdate'])->where('idea', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->name('update');
    Route::post('{idea}/group', [IdeasController::class, 'hqGroup'])->where('idea', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->name('group');
});

// Broker feedback (Dec 2026): "Finish your profile" in under five minutes.
Route::middleware(['web', EnsureTenantWorkspace::class, 'auth'])->prefix('profile/finish')->name('team.profile.')->group(function (): void {
    Route::get('/', [ProfileFinishController::class, 'show'])->name('finish');
    Route::post('/', [ProfileFinishController::class, 'save'])->middleware('throttle:60,1')->name('save');
    Route::post('bio', [ProfileFinishController::class, 'bio'])->middleware('throttle:10,1')->name('bio');
    Route::post('headshot', [ProfileFinishController::class, 'headshot'])->middleware('throttle:30,1')->name('headshot');
});
