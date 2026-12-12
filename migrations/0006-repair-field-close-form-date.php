<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $repair = require __DIR__ . '/0005-remove-field-close-form-date.php';
    if (!$repair instanceof Closure) throw new RuntimeException('Form Builder availability repair is unavailable.');
    $repair($pdo);
};
