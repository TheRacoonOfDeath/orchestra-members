<?php

declare(strict_types=1);

namespace Orchestra\Members\Profile;

/**
 * Checkboxes of other plugins in the section "Display" of the profile (`[orchestra_profile]` and
 * the wp-admin profile), e.g. orchestra-decorations' "Show seasonal decorations".
 *
 * Plugins describe them through the filter {@see self::FILTER} and store the choices on
 * {@see self::SAVED_ACTION}; orchestra-members renders and escapes the checkboxes and stores nothing.
 */
final class ProfileSettings
{
    /**
     * Filter: `list<array{id: string, label: string, hint?: string, value: bool}> $settings, int $userId`.
     */
    public const FILTER = 'orchestra_members_profile_settings';

    /**
     * Action: `int $userId, array<string, bool> $values` (setting ID => ticked), fired after the
     * profile was saved, with the settings that were on the form.
     */
    public const SAVED_ACTION = 'orchestra_members_profile_settings_saved';

    /** The checkboxes: `orchestra_members_settings[ID]`. */
    public const FIELD = 'orchestra_members_settings';

    /**
     * The settings on the form: `orchestra_members_settings_shown[]`. Only these are saved, so that
     * a form without them (e.g. while the plugin is off) changes nothing.
     */
    public const FIELD_SHOWN = 'orchestra_members_settings_shown';

    private const ID_PATTERN = '/^[a-z0-9_]{1,64}$/';

    /**
     * The settings of the user, in the order the plugins gave them. Entries without a valid ID or a
     * label are ignored, as are repeated IDs.
     *
     * @return list<ProfileSetting>
     */
    public function for(int $userId): array
    {
        $filtered = \apply_filters(self::FILTER, [], $userId);
        $settings = [];
        foreach (\is_array($filtered) ? $filtered : [] as $entry) {
            $setting = self::fromEntry($entry);
            if ($setting !== null && !isset($settings[$setting->id])) {
                $settings[$setting->id] = $setting;
            }
        }

        return \array_values($settings);
    }

    /**
     * Passes the choices of a submitted profile form to the plugins.
     *
     * @param array<mixed> $post
     */
    public function save(int $userId, array $post): void
    {
        $values = self::choices($post, $this->for($userId));
        if ($values !== []) {
            \do_action(self::SAVED_ACTION, $userId, $values);
        }
    }

    /**
     * The choices of the form for the given settings; settings that were not on it are left out.
     *
     * @param array<mixed> $post
     * @param list<ProfileSetting> $settings
     * @return array<string, bool>
     */
    public static function choices(array $post, array $settings): array
    {
        $shown = $post[self::FIELD_SHOWN] ?? [];
        $ticked = $post[self::FIELD] ?? [];
        if (!\is_array($shown)) {
            return [];
        }
        if (!\is_array($ticked)) {
            $ticked = [];
        }

        $values = [];
        foreach ($settings as $setting) {
            if (\in_array($setting->id, $shown, true)) {
                $values[$setting->id] = ($ticked[$setting->id] ?? '') === '1';
            }
        }

        return $values;
    }

    /**
     * The checkbox with its marker, named for {@see choices()}.
     */
    public static function checkbox(ProfileSetting $setting, string $htmlId, bool $disabled = false): string
    {
        return ($disabled ? '' : '<input type="hidden" name="' . self::FIELD_SHOWN . '[]" value="'
                . \esc_attr($setting->id) . '">')
            . '<input type="checkbox" id="' . \esc_attr($htmlId) . '" name="' . self::FIELD . '['
            . \esc_attr($setting->id) . ']" value="1"' . \checked($setting->value, true, false)
            . \disabled($disabled, true, false) . '>';
    }

    private static function fromEntry(mixed $entry): ?ProfileSetting
    {
        if (!\is_array($entry)) {
            return null;
        }
        $id = $entry['id'] ?? null;
        $label = $entry['label'] ?? null;
        $hint = $entry['hint'] ?? '';
        if (
            !\is_string($id)
            || \preg_match(self::ID_PATTERN, $id) !== 1
            || !\is_string($label)
            || \trim($label) === ''
        ) {
            return null;
        }

        return new ProfileSetting(
            $id,
            \trim($label),
            \is_string($hint) ? \trim($hint) : '',
            ($entry['value'] ?? false) === true
        );
    }
}
