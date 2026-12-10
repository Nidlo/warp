<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Measurement Field Definitions
    |--------------------------------------------------------------------------
    |
    | Structural definitions for the JSONB measurement data schema.
    | These define which fields exist per body section. They live in config
    | (not the database) because they define the data structure itself.
    |
    */

    // Sprint 36 - booth coverage. Adds 8 body fields the Ghana
    // ladies-measurement-booth lists (Across Back/Chest, Nipple to
    // Nipple, Hip Depth, Shoulder to Nipple/Underbust/Hip, Around Arm
    // 3/4), plus a new `garments` section for style-choice lengths
    // (Blouse, Kaba, Skirt, Slit, Dress, Cape) that the AI never
    // estimates - those are designer/customer inputs only.
    'measurement_fields' => [
        'upper_body' => [
            'shoulder',
            'bust',
            'underbust',
            'waist',
            'neck',
            'across_back',
            'across_chest',
            'nipple_to_nipple',
            'arm_length',
            'bicep',
            'around_arm_3_4',
            'wrist',
            'back_length',
        ],
        'lower_body' => [
            'hips',
            'hip_depth',
            'thigh',
            'inseam',
            'outseam',
            'knee',
            'ankle',
        ],
        'vertical' => [
            'full_height',
            'shoulder_to_nipple',
            'shoulder_to_underbust',
            'shoulder_to_waist',
            'shoulder_to_hip',
            'waist_to_knee',
            'waist_to_floor',
        ],
        'garments' => [
            'blouse_length',
            'kaba_length',
            'skirt_length',
            'slit_length',
            'dress_length',
            'cape',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation Rules
    |--------------------------------------------------------------------------
    |
    | Limits and thresholds for blueprint/measurement input validation.
    |
    */

    'validation' => [
        'max_reference_images' => 5,
        'max_free_text_length' => 500,
        'max_fabric_notes_length' => 200,
        'max_notes_length' => 500,
        'min_deadline_days' => 3,
        'rush_threshold_days' => 7,
        'max_measurement_profiles' => 10,
    ],

];
