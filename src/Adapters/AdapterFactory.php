<?php

declare(strict_types=1);

namespace App\Adapters;

use App\Adapters\Contracts\GuaraniAdapterInterface;
use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Adapters\Guarani\GuaraniMockAdapter;
use App\Adapters\Guarani\GuaraniRestAdapter;
use App\Adapters\Moodle\MoodleMockAdapter;
use App\Adapters\Moodle\MoodleRestAdapter;
use App\Config\Config;

final class AdapterFactory
{
    public static function createGuarani(Config $config): GuaraniAdapterInterface
    {
        if ($config->adapterMode === 'rest') {
            return new GuaraniRestAdapter($config);
        }

        $linksFile = $config->projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'mock-guarani-links.json';
        return new GuaraniMockAdapter($linksFile);
    }

    public static function createMoodle(Config $config): MoodleAdapterInterface
    {
        if ($config->adapterMode === 'rest') {
            return new MoodleRestAdapter($config);
        }

        $stateFile = $config->projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'mock-moodle-state.json';
        return new MoodleMockAdapter($stateFile);
    }
}
