<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$plugin = (string)file_get_contents($root . '/plugin.php');
$definitions = (string)file_get_contents($root . '/includes/definitions.php');
$render = (string)file_get_contents($root . '/public/render.php');
$submit = (string)file_get_contents($root . '/public/submit.php');
$ui = (string)file_get_contents($root . '/admin/_ui.php');
$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$check(str_contains($plugin, "'open_at_utc'     => ''")
    && str_contains($plugin, "'close_at_utc'    => ''")
    && str_contains($plugin, 'function fb_form_schedule_status'), 'schedule settings and status helpers are defined');
$check(str_contains($definitions, "'form_not_open' => 'This form will open on {datetime}.'")
    && str_contains($definitions, "'form_closed' => 'This form closed on {datetime}.'")
    && str_contains($definitions, 'Form opening must be before closing.'), 'portable definitions validate schedule ordering and messages');
$check(str_contains($render, 'fb_form_schedule_status($settings)')
    && str_contains($render, 'fb_form_schedule_message($settings, $scheduleStatus)'), 'public rendering hides forms outside the schedule');
$check(str_contains($submit, 'fb_form_schedule_status($settings)')
    && str_contains($submit, "if (\$scheduleStatus !== 'open')"), 'submission rechecks the schedule');
$check(str_contains($ui, 'var(--adam-primary-gradient')
    && str_contains($ui, 'var(--adam-on-primary'), 'primary buttons use Adiwira light and dark theme tokens');

if ($failures !== []) exit(1);
echo "RESULT: ALL PASS\n";
