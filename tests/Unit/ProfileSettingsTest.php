<?php

declare(strict_types=1);

namespace Orchestra\Members\Tests\Unit;

use Orchestra\Members\Profile\ProfileSetting;
use Orchestra\Members\Profile\ProfileSettings;
use Orchestra\Members\Tests\Fakes\WordPress;
use PHPUnit\Framework\TestCase;

final class ProfileSettingsTest extends TestCase
{
    private ProfileSettings $settings;

    protected function setUp(): void
    {
        WordPress::reset();
        $this->settings = new ProfileSettings();
        WordPress::$filters[ProfileSettings::FILTER][] = static function (array $settings, int $userId): array {
            $settings[] = [
                'id' => 'decorations',
                'label' => ' Show decorations ',
                'hint' => 'Snow',
                'value' => $userId === 5,
            ];
            $settings[] = ['id' => 'sounds', 'label' => 'Play sounds', 'value' => false];

            return $settings;
        };
    }

    public function testCollectsTheSettingsOfThePlugins(): void
    {
        $this->assertEquals(
            [
                new ProfileSetting('decorations', 'Show decorations', 'Snow', true),
                new ProfileSetting('sounds', 'Play sounds', '', false),
            ],
            $this->settings->for(5)
        );
    }

    public function testIgnoresInvalidAndRepeatedSettings(): void
    {
        WordPress::$filters[ProfileSettings::FILTER][] = static fn (array $settings): array => [
            ...$settings,
            ['id' => 'decorations', 'label' => 'Again', 'value' => false],
            ['id' => 'Bad-ID', 'label' => 'Bad', 'value' => true],
            ['id' => 'no_label', 'label' => ' ', 'value' => true],
            ['label' => 'No ID'],
            'not an array',
        ];

        $this->assertSame(['decorations', 'sounds'], \array_map(
            static fn (ProfileSetting $setting): string => $setting->id,
            $this->settings->for(5)
        ));
    }

    public function testNoSettingsWhenTheFilterReturnsNoList(): void
    {
        WordPress::$filters[ProfileSettings::FILTER] = [static fn (): string => 'oops'];

        $this->assertSame([], $this->settings->for(5));
    }

    public function testSavesOnlyTheSettingsThatWereOnTheForm(): void
    {
        $this->settings->save(5, [
            ProfileSettings::FIELD_SHOWN => ['decorations', 'unknown'],
            ProfileSettings::FIELD => ['sounds' => '1'],
        ]);

        $this->assertSame(
            [[ProfileSettings::SAVED_ACTION, [5, ['decorations' => false]]]],
            WordPress::$actions
        );
    }

    public function testTickedSettingIsTrue(): void
    {
        $this->settings->save(5, [
            ProfileSettings::FIELD_SHOWN => ['decorations', 'sounds'],
            ProfileSettings::FIELD => ['decorations' => '1'],
        ]);

        $this->assertSame(
            [[ProfileSettings::SAVED_ACTION, [5, ['decorations' => true, 'sounds' => false]]]],
            WordPress::$actions
        );
    }

    public function testNothingSavedFromAFormWithoutTheSettings(): void
    {
        $this->settings->save(5, ['display_name' => 'Anna']);
        $this->settings->save(5, [ProfileSettings::FIELD_SHOWN => 'decorations']);

        $this->assertSame([], WordPress::$actions);
    }
}
