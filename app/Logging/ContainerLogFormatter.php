<?php

namespace App\Logging;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;

class ContainerLogFormatter implements FormatterInterface
{
    public function format(LogRecord $record): string
    {
        if (config('diagnostics.log_format') === 'json') {
            return (new JsonFormatter)->format($record);
        }
        $level = $record->level->getName() === 'WARNING' ? 'WARN' : $record->level->getName();
        $timestamp = $record->datetime->setTimezone(new \DateTimeZone(config('app.timezone')))->format(config('diagnostics.time_format'));
        $levelColor = null;
        if (config('diagnostics.colorize')) {
            foreach (explode(',', (string) config('diagnostics.level_colors')) as $setting) {
                [$name, $color] = array_pad(explode(':', $setting, 2), 2, null);
                if (strtoupper(trim($name)) === $level) {
                    $levelColor = $color;
                    break;
                }
            }
        }
        $prefix = '['.$this->colorize($timestamp, config('diagnostics.timestamp_color')).']'
            .' ['.$this->colorize($level, $levelColor).']'
            .' ['.$this->colorize((string) config('app.name'), config('diagnostics.app_color')).']';
        $message = preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $record->message);
        $message = str_replace(["\r", "\n"], ['', '\\n'], $message);
        $line = $prefix.' '.$message;
        if (config('diagnostics.show_context') && ($record->context || $record->extra)) {
            $context = array_merge($record->extra, $record->context);
            $flags = JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR;
            $line .= config('diagnostics.single_line') ? ' | '.json_encode($context, $flags) : PHP_EOL.json_encode($context, $flags|JSON_PRETTY_PRINT);
        }
        return $line.PHP_EOL;
    }

    private function colorize(string $text, ?string $color): string
    {
        $colors = ['black' => 30, 'red' => 31, 'green' => 32, 'yellow' => 33, 'blue' => 34, 'magenta' => 35, 'cyan' => 36, 'white' => 37];
        $color = strtolower(trim((string) $color));

        if (! config('diagnostics.colorize') || ! isset($colors[$color])) {
            return $text;
        }

        return "\033[".$colors[$color].'m'.$text."\033[0m";
    }

    public function formatBatch(array $records): string
    {
        return implode('', array_map(fn (LogRecord $record) => $this->format($record), $records));
    }
}
