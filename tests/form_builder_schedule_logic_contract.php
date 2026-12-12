<?php
declare(strict_types=1);

define('PLUGIN_SYSTEM_LOADED', true);
if (!function_exists('add_action')) {
    function add_action(string $name, callable $callback, int $priority = 10): void {}
}
if (!function_exists('add_filter')) {
    function add_filter(string $name, callable $callback, int $priority = 10): void {}
}
if (!function_exists('get_locale')) {
    function get_locale(): string { return (string)($GLOBALS['fb_test_locale'] ?? 'en'); }
}
if (!function_exists('__')) {
    function __(string $text): string { return get_locale() === 'id' ? '[id] ' . $text : $text; }
}
require dirname(__DIR__) . '/plugin.php';

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$before = new DateTimeImmutable('2026-12-11 09:59:59', new DateTimeZone('UTC'));
$opens = new DateTimeImmutable('2026-12-11 10:00:00', new DateTimeZone('UTC'));
$closes = new DateTimeImmutable('2026-12-11 12:00:00', new DateTimeZone('UTC'));
$settings = array_merge(fb_default_settings(), [
    'open_at_utc' => '2026-12-11 10:00:00',
    'close_at_utc' => '2026-12-11 12:00:00',
]);

$check(fb_form_schedule_status($settings, $before) === 'not_open', 'form is unavailable before its opening instant');
$check(fb_form_schedule_status($settings, $opens) === 'open', 'opening boundary is inclusive');
$check(fb_form_schedule_status($settings, $closes) === 'closed', 'closing boundary is exclusive');
$check(fb_form_effective_status(['status'=>'closed','settings_json'=>json_encode($settings)], $opens) === 'closed', 'manual closed status remains closed');
$check(fb_form_effective_status(['status'=>'active','settings_json'=>json_encode($settings)], $closes) === 'closed', 'expired active form has effective closed status');
$check(fb_form_schedule_message($settings, 'closed', true) === 'This form is not accepting submissions.', 'manual closure does not show a scheduled date');
$check(fb_form_schedule_message($settings, 'closed', false) === 'This form closed on 11-12-2026 12:00.', 'scheduled closure shows its configured instant');
$check(fb_public_message_defaults('en')['form_closed_during_entry'] === 'This form is now closed. Your entries remain visible, but they can no longer be submitted.'
    && fb_public_message_defaults('en')['refresh_form'] === 'Refresh now', 'countdown and closure messages have portable defaults');
$GLOBALS['fb_test_locale'] = 'id';
$localizedDefaults = fb_public_message_defaults('id');
$GLOBALS['fb_test_locale'] = 'en';
$check($localizedDefaults['form_unavailable'] === '[id] This form is not accepting submissions.'
    && $localizedDefaults['form_opens_in'] === '[id] This form opens in {time}.'
    && $localizedDefaults['countdown_seconds'] === '[id] {value}s', 'active Core locale translates schedule defaults before per-form overlays');

$previousTimezone = date_default_timezone_get();
date_default_timezone_set('Asia/Jakarta');
$legacyDefinition = [
    'schema' => 1,
    'form' => [
        'slug' => 'legacy-close',
        'title' => 'Legacy close',
        'description' => '',
        'status' => 'active',
        'settings' => [],
        'css' => '',
        'js' => '',
        'fields' => [
            ['key'=>'row','parent'=>null,'type'=>'row','label'=>'','settings'=>['close_form_date'=>'2026-02-30']],
            ['key'=>'col','parent'=>'row','type'=>'col','label'=>'','settings'=>[]],
            ['key'=>'first','parent'=>'col','type'=>'text','label'=>'First','settings'=>['close_form_date'=>'2026-12-13']],
            ['key'=>'second','parent'=>'col','type'=>'text','label'=>'Second','settings'=>['close_form_date'=>'2026-12-11']],
            ['key'=>'hidden','parent'=>'col','type'=>'text','label'=>'Hidden','hidden'=>true,'settings'=>['close_form_date'=>'2026-02-30']],
        ],
    ],
];
$normalizedDefinition = fb_definition_decode($legacyDefinition);
$ignoredOnlyDefinition = $legacyDefinition;
$ignoredOnlyDefinition['form']['fields'][2]['settings'] = [];
$ignoredOnlyDefinition['form']['fields'][3]['settings'] = [];
$ignoredOnlyDefinition = fb_definition_decode($ignoredOnlyDefinition);
date_default_timezone_set($previousTimezone);
$check($normalizedDefinition['form']['settings']['close_at_utc'] === '2026-12-11 17:00:00', 'legacy field dates become the earliest form close instant in the site timezone');
$check(!isset($normalizedDefinition['form']['fields'][2]['settings']['close_form_date'])
    && !isset($normalizedDefinition['form']['fields'][3]['settings']['close_form_date'])
    && !isset($normalizedDefinition['form']['fields'][0]['settings']['close_form_date'])
    && !isset($normalizedDefinition['form']['fields'][4]['settings']['close_form_date']), 'legacy field dates are removed from normalized portable definitions');
$check(($ignoredOnlyDefinition['form']['settings']['close_at_utc'] ?? '') === ''
    && !str_contains(json_encode($ignoredOnlyDefinition, JSON_THROW_ON_ERROR), 'close_form_date'), 'definitions with only hidden or layout deadlines normalize without creating availability');

if ($failures !== []) exit(1);
echo "RESULT: ALL PASS\n";
