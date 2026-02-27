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

    'measurement_fields' => [
        'upper_body' => ['shoulder', 'bust', 'underbust', 'waist', 'neck', 'arm_length', 'bicep', 'wrist', 'back_length'],
        'lower_body' => ['hips', 'thigh', 'inseam', 'outseam', 'knee', 'ankle'],
        'vertical' => ['full_height', 'shoulder_to_waist', 'waist_to_knee', 'waist_to_floor'],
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
