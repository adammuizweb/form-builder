<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$plugin = (string)file_get_contents($root . '/plugin.php');
$settings = (string)file_get_contents($root . '/admin/settings.php');
$canvas = (string)file_get_contents($root . '/admin/_canvas.php');
$visual = (string)file_get_contents($root . '/admin/visual-builder.php');
$index = (string)file_get_contents($root . '/admin/index.php');
$render = (string)file_get_contents($root . '/public/render.php');
$submit = (string)file_get_contents($root . '/public/submit.php');
$definitions = (string)file_get_contents($root . '/includes/definitions.php');
$drafts = (string)file_get_contents($root . '/includes/visual-drafts.php');
$migration = (string)file_get_contents($root . '/migrations/0005-remove-field-close-form-date.php');
$repairMigration = (string)file_get_contents($root . '/migrations/0006-repair-field-close-form-date.php');
$ui = (string)file_get_contents($root . '/admin/_ui.php');
$build = (string)file_get_contents($root . '/tools/build-package.php');
$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$check(str_contains($plugin, "'open_at_utc'     => ''") && str_contains($plugin, "'close_at_utc'    => ''"), 'form defaults include optional opening and closing instants');
$check(str_contains($plugin, 'function fb_schedule_local_to_utc')
    && str_contains($plugin, 'app_parse_site_datetime_local')
    && str_contains($plugin, 'app_site_datetime_to_utc_mysql'), 'schedule input uses the configured site timezone and stores UTC');
$check(str_contains($plugin, "if (\$open && \$now < \$open) return 'not_open';")
    && str_contains($plugin, "if (\$close && \$now >= \$close) return 'closed';"), 'schedule boundaries are open-inclusive and close-exclusive');
$check(str_contains($settings, 'name="open_at"')
    && str_contains($settings, 'name="close_at"')
    && str_contains($settings, 'name="status"')
    && str_contains($settings, 'data-fb-clear-input="fb-open-at"')
    && str_contains($settings, 'data-fb-clear-input="fb-close-at"')
    && str_contains($settings, "'closed' => __('Closed (not accepting)')"), 'Form Settings own styled schedule controls with independent Clear actions');
$check(str_contains($ui, 'input[type=datetime-local]')
    && str_contains($ui, '.fba-input-action')
    && str_contains($ui, 'window.FormBuilderClearInputBound')
    && str_contains($ui, "input.value = '';"), 'admin schedule inputs share Form Builder styling and clear only their target value');
$check(!str_contains($canvas, 's_close_form_date')
    && !str_contains($visual, 'close_form_date')
    && str_contains($definitions, "unset(\$definition['form']['fields'][\$fieldIndex]['settings']['close_form_date'])")
    && !str_contains($definitions, "'preview_mode','close_form_date'"), 'field editors and portable definitions remove legacy field availability before validation');
$check(str_contains($migration, "\$formSettings['close_at_utc'] = \$candidates[0]")
    && str_contains($migration, "\$definition['form']['settings']['close_at_utc'] = \$draftCandidates[0]")
    && str_contains($migration, "unset(\$settings['close_form_date'])")
    && str_contains($migration, "unset(\$field['settings']['close_form_date'])"), 'migration preserves earliest field deadlines at form level before removing legacy settings');
$check(str_contains($migration, 'fb_export_form_definition')
    && str_contains($migration, 'fb_visual_definition_hash')
    && str_contains($migration, 'hash_equals($oldCanonicalHashes[$formId], $publishedHash)')
    && str_contains($migration, '$revision + 1'), 'migration advances clean draft baselines and invalidates stale editor revisions');
$check(hash_file('sha256', $root . '/migrations/0005-remove-field-close-form-date.php') === 'd44244dabc1c48552c28e3dd608f10127dd09f78b1f6c651a00375682a11df66'
    && str_contains($repairMigration, "require __DIR__ . '/0005-remove-field-close-form-date.php'"), 'published migration 0005 is frozen and later repairs are append-only');
$check(str_contains($render, "(\$form['status'] ?? '') === 'closed'")
    && str_contains($render, "fb_form_schedule_message(\$settings, \$scheduleStatus, (\$form['status'] ?? '') === 'closed')"), 'public rendering displays the closed state instead of form inputs');
$check(str_contains($render, 'data-fb-server-now')
    && str_contains($plugin, "register_frontend_route('form-builder-time'")
    && str_contains($render, "window.fetch('/form-builder-time/'")
    && str_contains($render, 'scheduleBaseNow = synchronizedNow + Math.max(0, responseReceived - requestStarted) / 2')
    && str_contains($render, "scheduleState === 'not_open'")
    && str_contains($render, "document.querySelectorAll('[data-fb-schedule-state]').length > 1")
    && str_contains($render, 'I18N.form_open_refresh')
    && str_contains($render, 'window.location.reload()')
    && str_contains($render, 'window.setInterval(syncSchedule, 1000)'), 'waiting forms count down from server time and avoid destructive reloads on multi-form pages');
$check(str_contains($render, 'untilClose <= 300000')
    && str_contains($render, 'function closeScheduledForm()')
    && str_contains($render, 'btn.disabled = true')
    && str_contains($render, 'event.stopImmediatePropagation()')
    && str_contains($render, 'scheduleAlert.textContent = I18N.form_closing_soon')
    && str_contains($render, 'window.clearInterval(scheduleTimer)')
    && !str_contains($render, 'form.submit()'), 'closing forms warn in the final five minutes and block browser submission without auto-submitting');
$check(substr_count($submit, "(\$form['status'] ?? '') === 'closed'") >= 2
    && substr_count($submit, 'fb_form_schedule_status($settings)') >= 2
    && str_contains($submit, 'fb_form_schedule_status(fb_form_settings($lockedFormRow))'), 'submission rejects manual and scheduled closure before and after mutation locks');
$check(str_contains($definitions, "['draft','active','closed','archived']")
    && str_contains($index, "status IN ('active','closed','draft')"), 'closed is a portable and workspace-visible lifecycle state');
$check(str_contains($definitions, 'Invalid form schedule.')
    && str_contains($definitions, 'Form opening must be before closing.'), 'portable definitions validate schedule format and ordering');
$check(str_contains($settings, 'Invalid form status.')
    && !str_contains($settings, "? \$_POST['status'] : 'draft'")
    && str_contains($settings, "if ((\$form['status'] ?? '') === 'archived')")
    && substr_count($settings, "\$form['status'] === 'archived' ? 'disabled' : ''") >= 6,
    'availability updates fail closed and disable mutations for archived forms');
$check(str_contains($drafts, "hash_equals(fb_visual_definition_hash(\$draftDefinition), \$currentHash)")
    && str_contains($drafts, 'published_sha256=?,updated_by=?,updated_at=NOW()')
    && str_contains($drafts, "\$nextRevision = (int)\$row['revision'] + 1"), 'clean migrated drafts repair stale canonical hashes with revision invalidation');
$check(str_contains($definitions, "\$defaults['form_unavailable'] = \$translate(")
    && str_contains($definitions, "'form_opens_in' => \$translate('This form opens in {time}.')")
    && str_contains($definitions, "'form_closing_soon' => \$translate('This form closes in less than five minutes.')")
    && str_contains($definitions, "'countdown_seconds' => \$translate('{value}s')")
    && str_contains($definitions, "'form_closed_during_entry' => \$translate('This form is now closed. Your entries remain visible, but they can no longer be submitted.')")
    && str_contains($visual, "json_encode(__('Unsaved field setting changes'))"), 'public countdown, closure, and changed field-setting messages use localized defaults');
$check(str_contains($ui, 'var(--adam-primary-gradient')
    && str_contains($ui, 'var(--adam-on-primary')
    && !str_contains($ui, '.fba-btn.primary { background: var(--adam-accent);'), 'primary buttons use Adiwira light and dark theme tokens');
$check(str_contains($build, "putenv('TZ=UTC')")
    && str_contains($build, "date_default_timezone_set('UTC')")
    && str_contains($build, "setExternalAttributesName(")
    && str_contains($build, '0100644 << 16'), 'package timestamps and file modes are reproducible across build environments');

if ($failures !== []) exit(1);
echo "RESULT: ALL PASS\n";
