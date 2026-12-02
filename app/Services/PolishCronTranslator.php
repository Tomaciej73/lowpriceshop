<?php

namespace App\Services;

use Cron\CronExpression as ScheduleExpression;
use Illuminate\Translation\MessageSelector;
use Lorisleiva\CronTranslator\CronExpression;
use Lorisleiva\CronTranslator\CronTranslator;
use Lorisleiva\CronTranslator\Field;

/** Use the existing cron parser with the application's Polish dictionary. */
class PolishCronTranslator extends CronTranslator
{
    public static function translate(string $cron, string $locale = 'en', bool $timeFormat24hours = false): string
    {
        if ($locale !== 'pl') {
            return parent::translate($cron, $locale, $timeFormat24hours);
        }

        $translations = trans('cron', [], 'pl');

        if ($cron === '@reboot') {
            return self::mbUcfirst($translations['fields']['extended']['@reboot']);
        }

        $expression = new class((new ScheduleExpression($cron))->getExpression(), $translations, true) extends CronExpression
        {
            public function langCountable(string $type, int $number, string $case = 'nominative'): array|string
            {
                if ($type === 'months' && $this->day->hasType('Once')) {
                    $case = 'genitive';
                }

                return parent::langCountable($type, $number, $case);
            }

            protected function declineCount(int $count, string $forms): string
            {
                return (new MessageSelector)->choose($forms, $count, 'pl');
            }
        };

        $parts = array_map(fn (Field $field): ?string => $field->translate(), self::orderFields($expression->getFields()));

        return self::mbUcfirst(implode(' ', array_filter($parts)));
    }
}
