<?php
/** Standalone test runtime for server-rendered eligibility. @package Agend\Tests */
if ( ! defined( 'AGEND_TESTS_ROOT' ) ) {
	define( 'AGEND_TESTS_ROOT', dirname( __DIR__, 3 ) );
	define( 'ABSPATH', AGEND_TESTS_ROOT . '/' );
	require_once AGEND_TESTS_ROOT . '/tests/wp-stubs.php';
	require_once AGEND_TESTS_ROOT . '/tests/elementor-stubs.php';
	require_once AGEND_TESTS_ROOT . '/tests/doubles.php';
}
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/record-context.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fields.php';
require_once AGEND_TESTS_ROOT . '/agend-content-access/tests/has-elementor-double.php';
foreach ( array( 'policy', 'fragment-rules', 'catalogue', 'viewer-facts', 'decision', 'frontend', 'conditions', 'condition-providers', 'condition-runtime', 'elementor', 'block-attributes', 'rules', 'access', 'condition-sets' ) as $part ) {
	require_once AGEND_TESTS_ROOT . '/agend-content-access/includes/class-agend-content-access-' . $part . '.php';
}
