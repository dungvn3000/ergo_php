<?php
// Without Composer: require this file (or one of the old php/Ergo*.php files) to load the Ergo\ classes and their old names.
spl_autoload_register(function (string $class) {
    if (str_starts_with($class, 'Ergo\\') && is_file($file = __DIR__ . '/src/' . substr($class, 5) . '.php')) require $file;
});
require_once __DIR__ . '/aliases.php';
