<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// CRON failure detection — must run every minute (mirrors Kohana Scheduler_Controller cron_last_active check)
Schedule::command('cron:heartbeat')->everyMinute();

// Auto-import FIO bank statements — every hour at :55, rules in bank_accounts_automatical_downloads
// determine which accounts are imported at which hour (mirrors Kohana AM_BANK_STATEMENTS='55')
Schedule::command('bank:import-statements')->cron('55 * * * *');

// Send queued emails every minute
Schedule::command('email:send-queue')->everyMinute();

// Send queued SMS messages every minute via configured drivers
Schedule::command('sms:send')->everyMinute();

// Export invoices + refunds to Pohoda XML on the 1st of each month at 06:00
Schedule::command('pohoda:export-monthly')->monthlyOn(1, '06:00');

// Součet kreditů zákazníků/členů k ultimu: po posledním importu z banky (23:55), před srážkou (00:03).
Schedule::command('stats:credit-snapshot')->monthlyOn(1, '00:01');

// Deduct member/entrance/device fees daily at 00:03 (skips unless today matches deduct_day)
Schedule::command('fees:deduct')->dailyAt('00:03')->withoutOverlapping(60);

// Activate debtor/payment-notice notifications every minute (rules filter by day/hour internally)
Schedule::command('notifications:activate')->everyMinute();

// Update allowed subnets redirections every hour (skips unless enabled in settings)
Schedule::command('subnets:update-allowed')->everyMinute();

// Mark expired members as former, remove devices, activate redirect at 00:09
Schedule::command('members:redirect-former')->dailyAt('00:09');

// Activate redirect for interrupted members at 00:09 (skips unless membership_interrupt_enabled)
Schedule::command('members:redirect-interrupted')->dailyAt('00:09');

// Activate redirect for applicants with expired connection test (skips unless duration configured)
Schedule::command('members:redirect-expired-applicants')->hourly();

// Activate redirect for pending customers (type=18, unsigned contract); auto-clears when admin
// changes type 18 → 2 after the contract is signed. Toggleable via pending_customer_redirect_enabled.
Schedule::command('members:redirect-pending-customers')->hourly();

// Activate redirect for members with insufficient credit (payment_blocked=1); auto-clears
// po dorovnání kreditu (ChargeOverdueFeesAction). Toggleable via payment_blocked_redirect_enabled.
Schedule::command('members:redirect-blocked')->hourly();

// Fáze B (IPoE): překlop self-learning line-id z RADIUS accountingu (line_id_seen)
// do line_ids (MAC→iface). No-op když nic nepřibylo.
Schedule::command('lineid:sync')->everyFiveMinutes();

// Drift schématu: živá DB vs otisk v repu (database/schema/fingerprint.json).
// Ruční změna schématu na produkci → warning `schema.drift` do logu. Krok 4e.
Schedule::command('schema:check')->dailyAt('05:40');

// Mark members with unpaid fee from previous month or older as pending_termination=1
// (per VOP — 1 měsíc neplacení = automatický konec smlouvy). Cron běží denně, ale
// work se provede jen v Setting('pending_termination_day', 14). Admin pak schvaluje
// ručně ve /members/pending-termination (rozhodnutí 2B — žádné auto-end smlouvy).
Schedule::command('members:mark-pending-termination')->dailyAt('06:30');

// SledovaniTV — denně synchronizovat seznam aktivních TV zákazníků (skips unless module enabled)
Schedule::command('sledovanitv:sync')->dailyAt('03:30');

// Audit trail (NIS2/ZoKB): denně dopředu vytvořit budoucí měsíční partitions
// audit_logs a dropnout partitions starší než audit.retention_months.
Schedule::command('audit:maintain-partitions')->dailyAt('02:15');

// Retence login_logs (NIS2/ZoKB): denně smazat přihlašovací záznamy starší než
// login_logs_retention_months (default 24; 0 = vypnuto).
Schedule::command('login-logs:prune')->dailyAt('02:20');

// Retence zmrazené legacy tabulky logs (starý Kohana audit): denně dropnout
// partitions starší než audit.retention_months (default 24; 0 = vypnuto).
Schedule::command('logs:prune-legacy')->dailyAt('02:25');
