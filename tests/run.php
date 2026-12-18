<?php

/**
 * Runner de tests mínimo, sin dependencias (no requiere Composer ni PHPUnit).
 *
 * Uso:
 *   php tests/run.php                 # todos los tests
 *   php tests/run.php Suspension      # solo los métodos cuyo nombre contiene "Suspension"
 *
 * Convención: cada archivo tests/*Test.php define la clase Tests\<Nombre>Test (extiende Tests\TestCase)
 * y cada método público que empieza con "test" es un caso.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Tests\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

$filter = $argv[1] ?? '';
$passed = 0;
$failed = [];

foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    $class = 'Tests\\' . basename($file, '.php');
    if (!class_exists($class)) {
        $failed[] = "{$class}: no se pudo cargar la clase";
        continue;
    }
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test') || ($filter !== '' && stripos($method, $filter) === false)) {
            continue;
        }
        /** @var \Tests\TestCase $test */
        $test = new $class();
        $name = basename($file, '.php') . '::' . $method;
        try {
            $test->setUp();
            $test->{$method}();
            $passed++;
            echo "  OK    {$name}\n";
        } catch (\Throwable $e) {
            $where = $e instanceof \Tests\AssertionFailed ? '' : ' [' . get_class($e) . ' en ' . basename($e->getFile()) . ':' . $e->getLine() . ']';
            $failed[] = "{$name}: {$e->getMessage()}{$where}";
            echo "  FALLA {$name}\n";
        } finally {
            $test->tearDown();
        }
    }
}

echo "\n" . $passed . ' OK, ' . count($failed) . " con fallas\n";
foreach ($failed as $f) {
    echo "  - {$f}\n";
}
exit($failed === [] ? 0 : 1);
