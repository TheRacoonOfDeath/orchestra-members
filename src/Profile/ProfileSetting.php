<?php

declare(strict_types=1);

namespace Orchestra\Members\Profile;

/**
 * A checkbox that another plugin adds to the profile (see {@see ProfileSettings}), e.g. whether the
 * user sees seasonal decorations. The plugin stores the value itself.
 */
final class ProfileSetting
{
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $hint,
        public readonly bool $value,
    ) {
    }
}
