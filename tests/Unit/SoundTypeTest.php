<?php

namespace Tests\Unit;

use App\Enums\SoundType;
use Tests\TestCase;

class SoundTypeTest extends TestCase
{
    public function test_sound_type_enum_exposes_expected_values_and_event_name(): void
    {
        $values = SoundType::values();

        $this->assertSame([
            'scan_add',
            'item_removed',
            'warning',
            'error',
            'checkout_success',
            'action_success',
        ], $values);

        foreach (SoundType::cases() as $case) {
            $this->assertSame('play-sound', $case->eventName());
        }

        // Nullable Livewire dispatch safely no-ops
        SoundType::ScanAdd->dispatch(null);
    }

    public function test_pos_sounds_config_defines_valid_global_settings_without_legacy_mappings(): void
    {
        $config = config('pos_sounds');

        $this->assertIsArray($config);
        $this->assertIsBool($config['enabled'] ?? null);
        $this->assertIsNumeric($config['default_volume'] ?? null);
        $this->assertGreaterThanOrEqual(0.0, (float) $config['default_volume']);
        $this->assertLessThanOrEqual(1.0, (float) $config['default_volume']);

        $this->assertIsInt($config['min_interval_ms'] ?? null);
        $this->assertGreaterThanOrEqual(0, $config['min_interval_ms']);

        $this->assertNotEmpty($config['storage_keys']['muted'] ?? null);
        $this->assertIsString($config['storage_keys']['muted']);

        $this->assertArrayNotHasKey('legacy_event_map', $config);
    }

    public function test_every_sound_type_has_a_valid_bounded_profile_in_config(): void
    {
        $sounds = config('pos_sounds.sounds');

        $this->assertIsArray($sounds);
        $this->assertSameSize(SoundType::cases(), $sounds);

        $allowedWaves = ['sine', 'triangle', 'sawtooth', 'square'];

        foreach (SoundType::cases() as $case) {
            $this->assertArrayHasKey($case->value, $sounds);
            $profile = $sounds[$case->value];

            $this->assertIsArray($profile);
            $this->assertArrayHasKey('file', $profile);
            $this->assertTrue(
                is_null($profile['file']) || (is_string($profile['file']) && trim($profile['file']) !== ''),
                "Profile [{$case->value}] file must be null or a non-empty string."
            );

            $this->assertIsNumeric($profile['gain'] ?? null);
            $this->assertGreaterThan(0.0, (float) $profile['gain']);
            $this->assertLessThanOrEqual(1.0, (float) $profile['gain']);

            $filterHz = $profile['filter_hz'] ?? null;
            $this->assertTrue(
                is_null($filterHz) || (is_numeric($filterHz) && (float) $filterHz > 0.0),
                "Profile [{$case->value}] filter_hz must be null or > 0."
            );

            $notes = $profile['notes'] ?? null;
            $this->assertIsArray($notes);
            $this->assertNotEmpty($notes);

            foreach ($notes as $note) {
                $this->assertIsArray($note);
                $this->assertContains($note['wave'] ?? null, $allowedWaves);
                $this->assertIsNumeric($note['freq'] ?? null);
                $this->assertGreaterThan(0.0, (float) $note['freq']);

                if (isset($note['freq_end'])) {
                    $this->assertIsNumeric($note['freq_end']);
                    $this->assertGreaterThan(0.0, (float) $note['freq_end']);
                }

                $this->assertIsInt($note['duration_ms'] ?? null);
                $this->assertGreaterThan(0, $note['duration_ms']);

                $this->assertIsInt($note['delay_ms'] ?? null);
                $this->assertGreaterThanOrEqual(0, $note['delay_ms']);
            }
        }
    }
}
