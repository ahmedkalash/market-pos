<?php

use App\Enums\SoundType;

return [
    'enabled' => (bool) env('POS_SOUNDS_ENABLED', true),

    'default_volume' => 0.7,

    'min_interval_ms' => 45,

    'storage_keys' => [
        'muted' => 'pos_sound_muted',
    ],

    'sounds' => [
        SoundType::ScanAdd->value => [
            'file' => null,
            'gain' => 0.45,
            'filter_hz' => null,
            'notes' => [
                [
                    'wave' => 'sine',
                    'freq' => 1046.0,
                    'duration_ms' => 65,
                    'delay_ms' => 0,
                ],
            ],
        ],

        SoundType::ItemRemoved->value => [
            'file' => null,
            'gain' => 0.32,
            'filter_hz' => null,
            'notes' => [
                [
                    'wave' => 'sine',
                    'freq' => 520.0,
                    'freq_end' => 360.0,
                    'duration_ms' => 75,
                    'delay_ms' => 0,
                ],
            ],
        ],

        SoundType::Warning->value => [
            'file' => null,
            'gain' => 0.38,
            'filter_hz' => null,
            'notes' => [
                [
                    'wave' => 'triangle',
                    'freq' => 587.0,
                    'duration_ms' => 70,
                    'delay_ms' => 0,
                ],
                [
                    'wave' => 'triangle',
                    'freq' => 440.0,
                    'duration_ms' => 85,
                    'delay_ms' => 95,
                ],
            ],
        ],

        SoundType::Error->value => [
            'file' => null,
            'gain' => 0.38,
            'filter_hz' => 650.0,
            'notes' => [
                [
                    'wave' => 'sawtooth',
                    'freq' => 220.0,
                    'duration_ms' => 95,
                    'delay_ms' => 0,
                ],
                [
                    'wave' => 'sawtooth',
                    'freq' => 165.0,
                    'duration_ms' => 135,
                    'delay_ms' => 110,
                ],
            ],
        ],

        SoundType::CheckoutSuccess->value => [
            'file' => null,
            'gain' => 0.45,
            'filter_hz' => null,
            'notes' => [
                [
                    'wave' => 'sine',
                    'freq' => 523.25,
                    'duration_ms' => 90,
                    'delay_ms' => 0,
                ],
                [
                    'wave' => 'sine',
                    'freq' => 659.25,
                    'duration_ms' => 90,
                    'delay_ms' => 75,
                ],
                [
                    'wave' => 'sine',
                    'freq' => 783.99,
                    'duration_ms' => 160,
                    'delay_ms' => 150,
                ],
            ],
        ],

        SoundType::ActionSuccess->value => [
            'file' => null,
            'gain' => 0.38,
            'filter_hz' => null,
            'notes' => [
                [
                    'wave' => 'sine',
                    'freq' => 659.25,
                    'duration_ms' => 75,
                    'delay_ms' => 0,
                ],
                [
                    'wave' => 'sine',
                    'freq' => 880.0,
                    'duration_ms' => 115,
                    'delay_ms' => 80,
                ],
            ],
        ],
    ],
];
