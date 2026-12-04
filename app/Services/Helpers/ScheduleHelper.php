<?php

namespace App\Services\Helpers;

use App\Console\Commands\CheckSmtpCertificate;
use App\Console\Commands\DeliverAccountMessages;
use App\Console\Commands\FetchAll;
use App\Console\Commands\FetchDue;
use App\Console\Commands\FetchExchangeRates;
use App\Console\Commands\PruneLogFiles;
use App\Models\UrlResearch;
use App\Services\PolishCronTranslator;
use Illuminate\Console\Scheduling\Schedule;
use Lorisleiva\CronTranslator\CronTranslator;
use Lorisleiva\CronTranslator\LanguageLoader;
use Throwable;
use Yoeriboven\LaravelLogDb\Models\LogMessage;

class ScheduleHelper
{
    /**
     * Invalid cron expression text.
     */
    public static function getInvalidCronText(): string
    {
        return __('Invalid cron expression');
    }

    /**
     * Parse cron expression and return a human-readable string or huma-readable invalid text.
     */
    public static function parseCronExpression(?string $expression): string
    {
        try {
            $locale = self::cronTranslatorLocale(app()->getLocale());

            return $locale === 'pl'
                ? PolishCronTranslator::translate($expression, 'pl')
                : CronTranslator::translate($expression, $locale);
        } catch (Throwable $e) {
            return self::getInvalidCronText();
        }
    }

    /**
     * cron-translator ships language folders (de, en, fr, ...) plus a few regional ones
     * (zh-TW). Try the full locale first so those keep their translation, then the
     * language alone (de_DE -> de), and fall back to English if neither exists.
     */
    public static function cronTranslatorLocale(string $locale): string
    {
        $parts = explode('_', str_replace('-', '_', trim($locale)));
        $language = strtolower($parts[0]);

        if ($language === '') {
            return 'en';
        }

        if ($language === 'pl') {
            return 'pl';
        }

        $candidates = isset($parts[1]) && $parts[1] !== ''
            ? [$language.'-'.strtoupper($parts[1]), $language]
            : [$language];

        foreach ($candidates as $candidate) {
            try {
                new LanguageLoader($candidate);

                return $candidate;
            } catch (Throwable) {
                // Not shipped by cron-translator, try the next candidate.
            }
        }

        return 'en';
    }

    /**
     * Register the scheduled commands for the application. Abstracted for testing.
     */
    public static function registerSchedule(Schedule $schedule): void
    {
        if (config('product_discovery.enabled')) {
            $schedule->command(\App\Console\Commands\DiscoverDueOffers::COMMAND)->everyMinute()->withoutOverlapping(5);
        }
        $mailDelivery = $schedule->command(DeliverAccountMessages::COMMAND)->everyMinute()->withoutOverlapping()->runInBackground();
        if (filled(config('diagnostics.schedule_output'))) {
            $mailDelivery->appendOutputTo(config('diagnostics.schedule_output'));
        }
        if (config('mail.tls_check.enabled')) {
            $schedule->command(CheckSmtpCertificate::COMMAND)
                ->cron(config('mail.tls_check.schedule'))
                ->timezone(config('app.timezone'))
                ->when(fn (): bool => config('mail.default') === 'smtp')
                ->withoutOverlapping()
                ->runInBackground();
        }
        // Check for new prices on the global schedule (products without a custom interval)
        $schedule->command(FetchAll::COMMAND, ['--log'])
            ->cron(SettingsHelper::getSetting('scrape_schedule', '0 6 * * *'));
        // Check for new prices on products with a custom interval that are due
        $schedule->command(FetchDue::COMMAND, ['--log'])
            ->everyMinute()
            // The command only enqueues jobs, so it finishes in seconds. Cap the
            // lock so a crashed/unclean run can't block the next minute for the
            // 24h default.
            ->withoutOverlapping(5);
        // Fetch exchange rates for currency conversion. The command does nothing while
        // conversion is off. Checking hourly also catches publications later than usual.
        // The providers still publish daily reference rates. Run in the background so
        // a cache rebuild after new rates does not delay the minute scrape.
        $schedule->command(FetchExchangeRates::COMMAND)
            ->cron(config('exchange_rates.refresh_schedule'))
            ->timezone(config('app.timezone'))
            ->withoutOverlapping(30)
            ->runInBackground();
        // Prune old log messages
        $schedule->command('model:prune', ['--model' => [LogMessage::class]])->daily();
        // Also remove old file logs when the daily channel has been disabled.
        if (filled(config('diagnostics.file_prune_schedule'))) {
            $schedule->command(PruneLogFiles::COMMAND)
                ->cron(config('diagnostics.file_prune_schedule'))
                ->timezone(config('app.timezone'))
                ->withoutOverlapping();
        }
        // Prune search research results.
        $schedule->command('model:prune', ['--model' => [UrlResearch::class]])->daily();
        // Prune expired Sanctum tokens
        $schedule->command('sanctum:prune-expired', ['--hours' => 24])->daily();
    }
}
