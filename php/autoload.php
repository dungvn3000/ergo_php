<?php
// Without Composer: require this file to load the Ergo\ classes (php/src).
spl_autoload_register(function (string $class) {
    if (str_starts_with($class, 'Ergo\\') && is_file($file = __DIR__ . '/src/' . substr($class, 5) . '.php')) require $file;
});
