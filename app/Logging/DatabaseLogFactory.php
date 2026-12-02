<?php

namespace App\Logging;

use Monolog\Logger;
use Yoeriboven\LaravelLogDb\DatabaseHandler;

class DatabaseLogFactory
{
    public function __invoke(array $config): Logger
    {
        return new Logger('Database', [new DatabaseHandler($config['level'])]);
    }
}
