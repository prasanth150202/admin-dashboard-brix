<?php

use App\Http\Controllers\AppsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutomationsController;
use App\Http\Controllers\EmailTemplatesController;
use App\Http\Controllers\FeatureRequestsController;
use App\Http\Controllers\IntegrationsController;
use App\Http\Controllers\ChatsController;
use App\Http\Controllers\ChecklistController;
use App\Http\Controllers\OverviewController;
use App\Http\Controllers\PayoutsController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SetupsController;
use App\Http\Controllers\StoresController;
use App\Http\Controllers\SupportFormController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TicketsController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1');
});

// Public: the merchant-facing support form.
Route::get('/support', [SupportFormController::class, 'show'])->name('support.form');
Route::post('/support', [SupportFormController::class, 'store'])->name('support.submit')->middleware('throttle:5,1');
Route::get('/support/thanks', [SupportFormController::class, 'thanks'])->name('support.thanks');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Team and admins.
    Route::get('/tickets', [TicketsController::class, 'index'])->name('tickets.index');
    Route::get('/tickets/new', [TicketsController::class, 'create'])->name('tickets.create');
    Route::post('/tickets', [TicketsController::class, 'store'])->name('tickets.store');
    Route::get('/tickets/{ticket}', [TicketsController::class, 'show'])->name('tickets.show');
    Route::patch('/tickets/{ticket}', [TicketsController::class, 'update'])->name('tickets.update');
    Route::post('/tickets/{ticket}/reply', [TicketsController::class, 'reply'])->name('tickets.reply');

    // The live chat inbox for the apps' in-app chats.
    Route::get('/chats', [ChatsController::class, 'index'])->name('chats.index');
    Route::get('/chats/feed', [ChatsController::class, 'feed'])->name('chats.feed');
    Route::post('/chats/{ticket}/messages', [ChatsController::class, 'send'])->name('chats.send')->middleware('throttle:60,1');
    Route::patch('/chats/{ticket}', [ChatsController::class, 'update'])->name('chats.update')->whereNumber('ticket');
    Route::post('/chats/quick-replies', [ChatsController::class, 'storeQuickReply'])->name('chats.quick-replies.store');
    Route::patch('/chats/quick-replies/{quickReply}', [ChatsController::class, 'updateQuickReply'])->name('chats.quick-replies.update');
    Route::delete('/chats/quick-replies/{quickReply}', [ChatsController::class, 'destroyQuickReply'])->name('chats.quick-replies.destroy');

    Route::get('/setups', [SetupsController::class, 'index'])->name('setups.index');
    Route::get('/setups/new', [SetupsController::class, 'create'])->name('setups.create');
    Route::post('/setups', [SetupsController::class, 'store'])->name('setups.store');
    Route::get('/setups/{setup}', [SetupsController::class, 'show'])->name('setups.show');
    Route::patch('/setups/{setup}', [SetupsController::class, 'update'])->name('setups.update');
    Route::delete('/setups/{setup}', [SetupsController::class, 'destroy'])->name('setups.destroy');
    Route::post('/setups/{setup}/tasks', [SetupsController::class, 'addTask'])->name('setups.tasks.store');
    Route::post('/setups/{setup}/tasks/{task}/toggle', [SetupsController::class, 'toggleTask'])->name('setups.tasks.toggle');
    Route::delete('/setups/{setup}/tasks/{task}', [SetupsController::class, 'destroyTask'])->name('setups.tasks.destroy');

    // Anyone can follow requests; who can raise or move them is checked by gate.
    Route::get('/features', [FeatureRequestsController::class, 'index'])->name('features.index');
    Route::get('/features/new', [FeatureRequestsController::class, 'create'])->name('features.create')->middleware('can:request-features');
    Route::post('/features', [FeatureRequestsController::class, 'store'])->name('features.store')->middleware('can:request-features');
    Route::get('/features/{feature}', [FeatureRequestsController::class, 'show'])->name('features.show');
    Route::patch('/features/{feature}', [FeatureRequestsController::class, 'update'])->name('features.update')->middleware('can:develop');
    Route::post('/features/{feature}/comments', [FeatureRequestsController::class, 'comment'])->name('features.comment');
    Route::delete('/features/{feature}', [FeatureRequestsController::class, 'destroy'])->name('features.destroy')->middleware('can:admin');

    Route::get('/plan', [PlanController::class, 'index'])->name('plan.index');
    Route::post('/plan/assign', [PlanController::class, 'assign'])->name('plan.assign');

    Route::get('/stores', [StoresController::class, 'index'])->name('stores.index');
    Route::get('/stores/{shop}', [StoresController::class, 'show'])->name('stores.show')->whereNumber('shop');
    Route::patch('/stores/{shop}', [StoresController::class, 'update'])->name('stores.update');

    // Admins get the overview; the team lands on tickets.
    Route::get('/', OverviewController::class)->name('overview');

    // Admins only: money, the Partner API connection and the team.
    Route::middleware('can:admin')->group(function () {
        Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');

        Route::get('/apps', [AppsController::class, 'index'])->name('apps.index');
        Route::get('/apps/{app}/checklist', [ChecklistController::class, 'edit'])->name('apps.checklist');
        Route::put('/apps/{app}/checklist', [ChecklistController::class, 'update'])->name('apps.checklist.update');

        Route::get('/stores/export', [StoresController::class, 'export'])->name('stores.export');

        Route::get('/payouts', [PayoutsController::class, 'index'])->name('payouts.index');
        Route::get('/payouts/{start}', [PayoutsController::class, 'show'])->name('payouts.show')->where('start', '\d{4}-\d{2}-\d{2}');
        Route::get('/payouts/{start}/export', [PayoutsController::class, 'export'])->name('payouts.export')->where('start', '\d{4}-\d{2}-\d{2}');

        Route::get('/team', [TeamController::class, 'index'])->name('team.index');
        Route::post('/team', [TeamController::class, 'store'])->name('team.store');
        Route::patch('/team/{user}', [TeamController::class, 'update'])->name('team.update');
        Route::delete('/team/{user}', [TeamController::class, 'destroy'])->name('team.destroy');

        // Email templates and the automations that send them when a store installs.
        Route::get('/templates', [EmailTemplatesController::class, 'index'])->name('templates.index');
        Route::get('/templates/new', [EmailTemplatesController::class, 'create'])->name('templates.create');
        Route::post('/templates', [EmailTemplatesController::class, 'store'])->name('templates.store');
        Route::get('/templates/{template}', [EmailTemplatesController::class, 'edit'])->name('templates.edit')->whereNumber('template');
        Route::put('/templates/{template}', [EmailTemplatesController::class, 'update'])->name('templates.update')->whereNumber('template');
        Route::delete('/templates/{template}', [EmailTemplatesController::class, 'destroy'])->name('templates.destroy')->whereNumber('template');
        Route::post('/templates/{template}/test', [EmailTemplatesController::class, 'test'])->name('templates.test')->whereNumber('template')->middleware('throttle:10,1');

        Route::get('/automations', [AutomationsController::class, 'index'])->name('automations.index');
        Route::post('/automations', [AutomationsController::class, 'store'])->name('automations.store');
        Route::get('/automations/{automation}', [AutomationsController::class, 'show'])->name('automations.show')->whereNumber('automation');
        Route::put('/automations/{automation}', [AutomationsController::class, 'update'])->name('automations.update')->whereNumber('automation');
        Route::delete('/automations/{automation}', [AutomationsController::class, 'destroy'])->name('automations.destroy')->whereNumber('automation');
        Route::post('/automations/{automation}/steps', [AutomationsController::class, 'addStep'])->name('automations.steps.store')->whereNumber('automation');
        Route::delete('/automations/{automation}/steps/{step}', [AutomationsController::class, 'destroyStep'])->name('automations.steps.destroy')->whereNumber(['automation', 'step']);

        Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
        Route::post('/settings/apps', [SettingsController::class, 'storeApp'])->name('settings.apps.store');
        Route::patch('/settings/apps/{app}', [SettingsController::class, 'renameApp'])->name('settings.apps.update');
        Route::delete('/settings/apps/{app}', [SettingsController::class, 'destroyApp'])->name('settings.apps.destroy');
        Route::post('/settings/test', [SettingsController::class, 'test'])->name('settings.test');
        Route::post('/settings/sync', [SettingsController::class, 'sync'])->name('settings.sync');
        Route::post('/settings/api-keys', [SettingsController::class, 'storeApiKey'])->name('settings.api-keys.store');
        Route::patch('/settings/api-keys/{key}', [SettingsController::class, 'updateApiKey'])->name('settings.api-keys.update');
        Route::delete('/settings/api-keys/{key}', [SettingsController::class, 'destroyApiKey'])->name('settings.api-keys.destroy');

        Route::post('/settings/webhooks', [IntegrationsController::class, 'storeWebhook'])->name('settings.webhooks.store');
        Route::patch('/settings/webhooks/{webhook}', [IntegrationsController::class, 'updateWebhook'])->name('settings.webhooks.update');
        Route::delete('/settings/webhooks/{webhook}', [IntegrationsController::class, 'destroyWebhook'])->name('settings.webhooks.destroy');
        Route::post('/settings/webhooks/{webhook}/test', [IntegrationsController::class, 'testWebhook'])->name('settings.webhooks.test');
        Route::post('/settings/webhooks/{webhook}/secret', [IntegrationsController::class, 'rotateSecret'])->name('settings.webhooks.secret');
        Route::post('/settings/deliveries/{delivery}/retry', [IntegrationsController::class, 'retryDelivery'])->name('settings.deliveries.retry');
        Route::put('/settings/notifications', [IntegrationsController::class, 'saveNotifications'])->name('settings.notifications.save');
        Route::post('/settings/notifications/test', [IntegrationsController::class, 'testNotification'])->name('settings.notifications.test');
        Route::put('/settings/brevo', [IntegrationsController::class, 'saveBrevo'])->name('settings.brevo.save');
        Route::post('/settings/brevo/test', [IntegrationsController::class, 'testBrevo'])->name('settings.brevo.test');
        Route::post('/settings/brevo/push', [IntegrationsController::class, 'pushAllToBrevo'])->name('settings.brevo.push');
    });
});
