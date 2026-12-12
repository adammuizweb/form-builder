<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    if (!function_exists('fb_export_form_definition') || !function_exists('fb_visual_definition_hash')
        || !function_exists('fb_get_form') || !function_exists('fb_form_settings') || !function_exists('fb_field_types')) {
        require_once dirname(__DIR__) . '/plugin.php';
    }
    if (!function_exists('fb_export_form_definition') || !function_exists('fb_visual_definition_hash')
        || !function_exists('fb_get_form') || !function_exists('fb_form_settings') || !function_exists('fb_field_types')) {
        throw new RuntimeException('Form Builder draft migration helpers are unavailable.');
    }
    $fieldTypes = fb_field_types();
    $convertDate = static function (mixed $value): ?string {
        if (!is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) return null;
        $local = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value . 'T00:00', new DateTimeZone(date_default_timezone_get()));
        $errors = DateTimeImmutable::getLastErrors();
        if (!$local instanceof DateTimeImmutable
            || ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))
            || $local->format('Y-m-d\TH:i') !== $value . 'T00:00') return null;
        return $local->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    };
    $validUtc = static function (mixed $value): bool {
        if (!is_string($value)) return false;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $date instanceof DateTimeImmutable
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format('Y-m-d H:i:s') === $value;
    };

    $pdo->beginTransaction();
    try {
        $fields = $pdo->query("SELECT id,form_id,type,is_hidden,deleted_at,settings_json FROM fb_fields WHERE settings_json LIKE '%close_form_date%' FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $forms = [];
        $legacySettingsByForm = [];
        foreach ($fields as $field) {
            $settings = json_decode((string)$field['settings_json'], true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($settings) || !array_key_exists('close_form_date', $settings)) continue;
            if ($field['deleted_at'] === null) {
                $legacySettingsByForm[(int)$field['form_id']][(int)$field['id']] = $settings;
            }
            if ($field['deleted_at'] === null && (int)$field['is_hidden'] === 0
                && empty($fieldTypes[(string)$field['type']]['container'])) {
                $closeAt = $convertDate($settings['close_form_date']);
                if ($closeAt === null) throw new RuntimeException('Invalid legacy field close date.');
                $forms[(int)$field['form_id']][] = $closeAt;
            }
        }

        $drafts = $pdo->query("SELECT form_id,definition_json,revision,published_sha256 FROM fb_builder_drafts FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $draftsByForm = [];
        foreach ($drafts as $draft) $draftsByForm[(int)$draft['form_id']] = $draft;

        $canonicalHash = static function (int $formId, array $legacySettings = []) use ($pdo): string {
            $definition = fb_export_form_definition($pdo, $formId, true);
            if ($legacySettings !== []) {
                $fieldIds = [];
                $selectFields = $pdo->prepare('SELECT id,field_key FROM fb_fields WHERE form_id=? AND deleted_at IS NULL');
                $selectFields->execute([$formId]);
                foreach ($selectFields->fetchAll(PDO::FETCH_ASSOC) ?: [] as $field) $fieldIds[(string)$field['field_key']] = (int)$field['id'];
                foreach ($definition['form']['fields'] as &$field) {
                    $fieldId = $fieldIds[(string)$field['key']] ?? 0;
                    if (isset($legacySettings[$fieldId]['close_form_date'])) {
                        $normalized = $field['settings'];
                        $ordered = [];
                        foreach ($legacySettings[$fieldId] as $key => $value) {
                            if ($key === 'close_form_date') $ordered[$key] = $value;
                            elseif (array_key_exists($key, $normalized)) $ordered[$key] = $normalized[$key];
                        }
                        foreach ($normalized as $key => $value) {
                            if (!array_key_exists($key, $ordered)) $ordered[$key] = $value;
                        }
                        $field['settings'] = $ordered;
                    }
                }
                unset($field);
            }
            $form = fb_get_form($pdo, $formId);
            if ($form === null) throw new RuntimeException('Visual draft belongs to a missing form.');
            $definition['form']['settings']['unsafe_code_enabled'] = (fb_form_settings($form)['unsafe_code_enabled'] ?? false) === true;
            return fb_visual_definition_hash($definition);
        };

        $oldCanonicalHashes = [];
        foreach (array_keys($legacySettingsByForm) as $formId) {
            if (!isset($draftsByForm[$formId])) continue;
            $oldCanonicalHashes[$formId] = $canonicalHash($formId, $legacySettingsByForm[$formId]);
        }

        if ($forms !== []) {
            $selectForm = $pdo->prepare('SELECT settings_json FROM fb_forms WHERE id = ? FOR UPDATE');
            $updateForm = $pdo->prepare('UPDATE fb_forms SET settings_json = ? WHERE id = ?');
            foreach ($forms as $formId => $candidates) {
                $selectForm->execute([$formId]);
                $formSettingsJson = $selectForm->fetchColumn();
                if ($formSettingsJson === false) throw new RuntimeException('Legacy field belongs to a missing form.');
                $formSettings = $formSettingsJson === null || $formSettingsJson === ''
                    ? []
                    : json_decode((string)$formSettingsJson, true, 64, JSON_THROW_ON_ERROR);
                if (!is_array($formSettings)) throw new RuntimeException('Invalid form settings.');
                $currentClose = $formSettings['close_at_utc'] ?? '';
                if ($currentClose !== '' && !$validUtc($currentClose)) throw new RuntimeException('Invalid existing form close instant.');
                if (is_string($currentClose) && $currentClose !== '') $candidates[] = $currentClose;
                sort($candidates, SORT_STRING);
                $formSettings['close_at_utc'] = $candidates[0];
                $updateForm->execute([json_encode($formSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $formId]);
            }
        }

        $updateField = $pdo->prepare('UPDATE fb_fields SET settings_json = ? WHERE id = ?');
        foreach ($fields as $field) {
            $settings = json_decode((string)$field['settings_json'], true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($settings) || !array_key_exists('close_form_date', $settings)) continue;
            unset($settings['close_form_date']);
            $updateField->execute([$settings === [] ? null : json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (int)$field['id']]);
        }

        $newCanonicalHashes = [];
        foreach (array_keys($oldCanonicalHashes) as $formId) {
            $newCanonicalHashes[$formId] = $canonicalHash($formId);
        }

        $updateDraft = $pdo->prepare('UPDATE fb_builder_drafts SET definition_json=?,revision=?,published_sha256=? WHERE form_id=? AND revision=?');
        foreach ($draftsByForm as $formId => $draft) {
            $definition = json_decode((string)$draft['definition_json'], true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($definition['form']['fields'] ?? null)) continue;
            $draftCandidates = [];
            $changed = false;
            foreach ($definition['form']['fields'] as &$field) {
                if (!is_array($field['settings'] ?? null) || !array_key_exists('close_form_date', $field['settings'])) continue;
                if (empty($field['hidden']) && empty($fieldTypes[(string)($field['type'] ?? '')]['container'])) {
                    $closeAt = $convertDate($field['settings']['close_form_date']);
                    if ($closeAt === null) throw new RuntimeException('Invalid legacy draft close date.');
                    $draftCandidates[] = $closeAt;
                }
                unset($field['settings']['close_form_date']);
                $changed = true;
            }
            unset($field);
            if ($draftCandidates !== []) {
                if (!is_array($definition['form']['settings'] ?? null)) throw new RuntimeException('Invalid draft form settings.');
                $draftClose = $definition['form']['settings']['close_at_utc'] ?? '';
                if ($draftClose !== '' && !$validUtc($draftClose)) throw new RuntimeException('Invalid existing draft close instant.');
                if (is_string($draftClose) && $draftClose !== '') $draftCandidates[] = $draftClose;
                sort($draftCandidates, SORT_STRING);
                $definition['form']['settings']['close_at_utc'] = $draftCandidates[0];
            }
            $publishedHash = (string)$draft['published_sha256'];
            if (isset($oldCanonicalHashes[$formId], $newCanonicalHashes[$formId])
                && hash_equals($oldCanonicalHashes[$formId], $publishedHash)) {
                $publishedHash = $newCanonicalHashes[$formId];
                $changed = true;
            }
            if (!$changed) continue;
            $revision = (int)$draft['revision'];
            $updateDraft->execute([
                json_encode($definition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $revision + 1,
                $publishedHash,
                $formId,
                $revision,
            ]);
            if ($updateDraft->rowCount() !== 1) throw new RuntimeException('Visual draft changed during migration.');
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
};
