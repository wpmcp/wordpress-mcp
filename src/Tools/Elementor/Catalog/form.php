<?php

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'form' widget (issue #59; field options and actions: wpmcp-pro#833, #834). */
return [
    'type' => 'form',
    'title' => 'Form',
    'category' => 'pro-elements',
    'purpose' => 'Front-end form with configurable fields and actions (contact, lead capture).',
    'keywords' => [
        'contact',
        'lead',
        'input',
        'submit',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'form_name' => [
            'type' => 'string',
            'description' => 'Internal name of the form.',
            'default' => 'New Form',
        ],
        'form_fields' => [
            'type' => 'repeater',
            'description' => 'The form fields.',
            'fields' => [
                'custom_id' => [
                    'type' => 'string',
                    'description' => 'Field id used in submissions and email shortcodes.',
                ],
                'field_type' => [
                    'type' => 'choice',
                    'description' => 'The field type.',
                    'enum' => [
                        'text',
                        'email',
                        'textarea',
                        'url',
                        'tel',
                        'radio',
                        'select',
                        'checkbox',
                        'acceptance',
                        'number',
                        'date',
                        'time',
                        'upload',
                        'password',
                        'html',
                        'hidden',
                        'step',
                    ],
                    'default' => 'text',
                ],
                'field_label' => [
                    'type' => 'string',
                    'description' => 'The visible field label.',
                ],
                'placeholder' => [
                    'type' => 'string',
                    'description' => 'Placeholder text.',
                ],
                'required' => [
                    'type' => 'bool',
                    'description' => 'Whether the field is required.',
                    'on' => 'true',
                    'off' => '',
                ],
                'field_options' => [
                    'type' => 'string',
                    'description' => 'Select, radio and checkbox options, one per line; label|value gives a separate value.',
                ],
                'width' => [
                    'type' => 'choice',
                    'description' => 'Column width in percent; empty uses the default.',
                    'enum' => [
                        '',
                        '100',
                        '80',
                        '75',
                        '70',
                        '66',
                        '60',
                        '50',
                        '40',
                        '33',
                        '30',
                        '25',
                        '20',
                    ],
                ],
            ],
        ],
        'button_text' => [
            'type' => 'string',
            'description' => 'The submit button label.',
            'default' => 'Send',
        ],
        'submit_actions' => [
            'type' => 'choices',
            'description' => 'Actions after a submit, in order.',
            'enum' => [
                'save-to-database',
                'email',
                'redirect',
            ],
            'default' => [
                'email',
            ],
        ],
        'email_to' => [
            'type' => 'string',
            'description' => 'Email action recipients, comma separated.',
        ],
        'email_subject' => [
            'type' => 'string',
            'description' => 'Email action subject.',
        ],
        'success_message' => [
            'type' => 'string',
            'description' => 'Message shown after a successful submit (turns on custom messages).',
            'sets' => [
                'custom_messages' => 'yes',
            ],
        ],
        'redirect_to' => [
            'type' => 'url',
            'description' => 'Redirect action target: an http(s) URL or a site path.',
        ],
    ],
];
