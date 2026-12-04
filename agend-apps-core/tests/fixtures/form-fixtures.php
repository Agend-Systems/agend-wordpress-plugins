<?php

declare( strict_types=1 );

const AGEND_TEST_FORM_ID = '127700f8-0c2b-4bf2-b145-006ab7707114';

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/class-agend-apps-api.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/class-agend-apps-endpoint-scopes.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/class-agend-apps-key-scopes.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/api/sites.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/api/forms.php';

function agend_test_queue_form( array $definition = array(), string $slug = 'renamed-eligibility' ): void {
	Agend_Test_WP::queue_response(
		200,
		array(
			'success' => true,
			'data'    => array(
				'forms' => array(
					array(
						'id'   => AGEND_TEST_FORM_ID,
						'name' => 'Eligibility',
						'slug' => $slug,
						'url'  => 'https://portal.example.org/o/example/f/' . $slug,
					),
				),
			),
		)
	);
	Agend_Test_WP::queue_response(
		200,
		array(
			'success' => true,
			'data'    => $definition + array(
				'id'                             => AGEND_TEST_FORM_ID,
				'name'                           => 'Eligibility',
				'fields'                         => array(),
				'confirmation_mode'              => 'message',
				'creates_login'                  => false,
				'organisation_turnstile_site_key' => 'public-website-key',
			),
		)
	);
}
