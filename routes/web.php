<?php

use App\Http\Controllers\AiAlertController;
use App\Http\Controllers\AiTrainingController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BulkController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\CallController;
use App\Http\Controllers\CollectorController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

// Meta calls this (no login; every POST is checked against Meta's signature instead).
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify']);
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive']);

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/password', [PasswordController::class, 'update'])->name('password.update');

    // Everything else needs a password the user chose themselves.
    Route::middleware('password.changed')->group(function () {
        Route::get('/', HomeController::class)->name('home');

        Route::middleware('perm:users.manage')->group(function () {
            Route::get('/users', [UserController::class, 'index'])->name('users.index');
            Route::post('/users', [UserController::class, 'store'])->name('users.store');
            Route::put('/users/{user}/access', [UserController::class, 'updateAccess'])->name('users.access');
            Route::put('/users/{user}/password', [UserController::class, 'resetPassword'])->name('users.password');
            Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        });

        Route::get('/logs', [AuditLogController::class, 'index'])->middleware('perm:logs.view')->name('logs.index');

        /* ---------- Pages ---------- */
        Route::get('/collector', [CollectorController::class, 'page'])->middleware('perm:businesses.view,collector.run')->name('collector');
        Route::get('/crm', [CrmController::class, 'page'])->middleware('perm:crm.view')->name('crm');
        Route::get('/templates', [TemplateController::class, 'page'])->middleware('perm:templates.manage,settings.manage')->name('templates');
        Route::get('/collector/export.csv', [BusinessController::class, 'export'])->middleware('perm:businesses.export')->name('businesses.export');
        Route::get('/inbox', [InboxController::class, 'page'])->middleware('perm:inbox.view')->name('inbox');
        Route::get('/ai-alerts', [AiAlertController::class, 'index'])->middleware('perm:inbox.view')->name('ai-alerts');
        Route::get('/ai-training', [AiTrainingController::class, 'page'])->middleware('perm:ai.teach')->name('ai-training');
        Route::get('/bulk', [BulkController::class, 'page'])->middleware('perm:bulk.send')->name('bulk');

        /* ---------- JSON used by the pages (same session login, CSRF-protected) ---------- */
        Route::prefix('api')->group(function () {
            Route::middleware('perm:collector.run')->group(function () {
                Route::post('/collector/start', [CollectorController::class, 'start']);
                Route::post('/collector/stop', [CollectorController::class, 'stop']);
            });
            Route::get('/collector/status', [CollectorController::class, 'status'])->middleware('perm:collector.run,businesses.view');

            Route::get('/businesses', [BusinessController::class, 'index'])->middleware('perm:businesses.view,collector.run');
            Route::post('/businesses', [BusinessController::class, 'store'])->middleware('perm:businesses.edit');
            Route::middleware('perm:crm.write,businesses.edit')->group(function () {
                Route::put('/businesses/{business}/active', [BusinessController::class, 'setActive']);
                Route::put('/businesses/{business}/no-whatsapp', [BusinessController::class, 'setNoWhatsapp']);
                Route::post('/messages', [MessageController::class, 'store']);
                Route::put('/messages/{message}/status', [MessageController::class, 'updateStatus']);
                Route::delete('/messages/{message}', [MessageController::class, 'destroy']);
            });

            Route::middleware('perm:crm.view')->group(function () {
                Route::get('/crm/businesses', [CrmController::class, 'list']);
                Route::get('/crm/businesses/{business}', [CrmController::class, 'show']);
            });
            Route::post('/crm/businesses/{business}/notes', [CrmController::class, 'storeNote'])->middleware('perm:crm.write');
            Route::delete('/notes/{note}', [CrmController::class, 'destroyNote']); // admin only, checked inside

            Route::get('/templates', [TemplateController::class, 'index']);
            Route::get('/projects', [ProjectController::class, 'index']);
            Route::middleware('perm:settings.manage')->group(function () {
                Route::post('/projects', [ProjectController::class, 'store']);
                Route::put('/projects/{project}', [ProjectController::class, 'update']);
                Route::delete('/projects/{project}', [ProjectController::class, 'destroy']);
                Route::put('/ad-sources/{adSource}', [ProjectController::class, 'mapAd']);
            });
            Route::post('/templates/last-used', [TemplateController::class, 'lastUsed']);
            Route::middleware('perm:templates.manage')->group(function () {
                Route::post('/templates', [TemplateController::class, 'store']);
                Route::put('/templates/{template}', [TemplateController::class, 'update']);
                Route::delete('/templates/{template}', [TemplateController::class, 'destroy']);
            });
            Route::put('/settings', [SettingController::class, 'update']); // per-field permissions inside

            /* WhatsApp inbox */
            Route::middleware('perm:inbox.view')->group(function () {
                Route::get('/inbox/conversations', [InboxController::class, 'conversations']);
                Route::get('/inbox/unread', [InboxController::class, 'unread']);
                Route::get('/inbox/media/{message}', [InboxController::class, 'media']);
                Route::get('/inbox/{waId}', [InboxController::class, 'show'])->where('waId', '[0-9+]+');
                Route::post('/inbox/{waId}/read', [InboxController::class, 'markRead'])->where('waId', '[0-9+]+');
                Route::get('/inbox/{waId}/notes', [InboxController::class, 'notes'])->where('waId', '[0-9+]+');
                Route::post('/inbox/{waId}/notes', [InboxController::class, 'storeNote'])->where('waId', '[0-9+]+');
                Route::delete('/inbox/notes/{note}', [InboxController::class, 'destroyNote']);
                Route::get('/ai-alerts/unread', [AiAlertController::class, 'unread']);
                Route::post('/ai-alerts/read-all', [AiAlertController::class, 'markAllRead']);
                Route::post('/ai-alerts/{alert}/read', [AiAlertController::class, 'markRead']);
            });
            Route::middleware('perm:ai.teach')->group(function () {
                Route::post('/ai-examples', [AiTrainingController::class, 'store']);
                Route::put('/ai-examples/{example}', [AiTrainingController::class, 'update']);
                Route::delete('/ai-examples/{example}', [AiTrainingController::class, 'destroy']);
                Route::post('/ai-questions/{question}/resolve', [AiTrainingController::class, 'resolve']);
                Route::get('/inbox/{waId}/ai-question', [AiTrainingController::class, 'chatQuestion'])->where('waId', '[0-9+]+');
            });
            Route::post('/inbox/messages/{message}/forward', [InboxController::class, 'forward'])->middleware(['perm:inbox.view', 'perm:inbox.send']);
            Route::delete('/inbox/messages/{message}', [InboxController::class, 'destroy'])->middleware('perm:inbox.delete');
            Route::post('/inbox/{waId}/entry-window', [InboxController::class, 'entryWindow'])->middleware('perm:inbox.ad_window')->where('waId', '[0-9+]+');
            Route::put('/inbox/{waId}/status', [InboxController::class, 'status'])->middleware('perm:inbox.tag')->where('waId', '[0-9+]+');
            Route::put('/inbox/{waId}/tag', [InboxController::class, 'tag'])->middleware('perm:inbox.tag')->where('waId', '[0-9+]+');
            Route::post('/inbox/{waId}/messages', [InboxController::class, 'send'])->middleware('perm:inbox.send')->where('waId', '[0-9+]+');

            /* WhatsApp calls */
            Route::get('/calls/config', [CallController::class, 'config'])->middleware('perm:calls.receive,calls.make');
            Route::get('/calls', [CallController::class, 'history'])->middleware('perm:inbox.view');
            Route::middleware('perm:calls.receive')->group(function () {
                Route::get('/calls/ringing', [CallController::class, 'ringing']);
                Route::get('/calls/{callId}/offer', [CallController::class, 'offer']);
                Route::post('/calls/{callId}/claim', [CallController::class, 'claim']);
                Route::post('/calls/{callId}/release', [CallController::class, 'release']);
                Route::post('/calls/{callId}/answer', [CallController::class, 'answer']);
                Route::post('/calls/{callId}/reject', [CallController::class, 'reject']);
            });
            Route::post('/calls/{callId}/hangup', [CallController::class, 'hangup'])->middleware('perm:calls.receive,calls.make');
            Route::middleware('perm:calls.receive,calls.make')->group(function () {
                Route::post('/calls/{callId}/recording', [CallController::class, 'recordingChunk']);
                Route::post('/calls/{callId}/recording/finish', [CallController::class, 'recordingFinish']);
            });
            Route::get('/call-recordings/{call}', [CallController::class, 'recording'])->middleware('perm:calls.recordings');
            Route::middleware('perm:calls.make')->group(function () {
                Route::post('/calls', [CallController::class, 'start']);
                Route::get('/inbox/{waId}/call-permission', [CallController::class, 'permission'])->where('waId', '[0-9+]+');
                Route::post('/inbox/{waId}/call-permission', [CallController::class, 'requestPermission'])->where('waId', '[0-9+]+');
            });
            Route::get('/inbox-media/stats', [InboxController::class, 'mediaStats']); // admin only, checked inside
            Route::post('/inbox-media/purge', [InboxController::class, 'purgeMedia']);
            Route::middleware('perm:settings.manage')->group(function () {
                Route::get('/backup/status', [BackupController::class, 'status']);
                Route::post('/backup/run', [BackupController::class, 'run']);
                Route::get('/whatsapp/calling', [CallController::class, 'settings']);
                Route::post('/whatsapp/calling', [CallController::class, 'updateSettings']);
                Route::post('/calls/recording-setting', [CallController::class, 'setRecording']);
            });

            /* Push notifications (any signed-in user, for their own devices) */
            Route::get('/push/config', [PushController::class, 'config']);
            Route::post('/push/subscribe', [PushController::class, 'subscribe']);
            Route::post('/push/unsubscribe', [PushController::class, 'unsubscribe']);

            /* Bulk WhatsApp + Meta templates */
            Route::get('/whatsapp/templates', [BulkController::class, 'metaTemplates'])->middleware('perm:bulk.send,whatsapp.paid');
            Route::middleware('perm:bulk.send')->group(function () {
                Route::post('/bulk/preview', [BulkController::class, 'preview']);
                Route::post('/bulk/start', [BulkController::class, 'start'])->middleware('perm:whatsapp.paid'); // mass sending is paid
                Route::get('/bulk/status', [BulkController::class, 'status']);
                Route::post('/bulk/stop', [BulkController::class, 'stop']);
                Route::post('/templates/{template}/submit-meta', [BulkController::class, 'submitMeta']);
            });
        });
    });
});
