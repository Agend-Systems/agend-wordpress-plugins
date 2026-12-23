<?php
/** @package Agend\Tests */
declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use Agend_Apps_Workflows as Workflows;
use GFAPI;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class GravityFormsWorkflowsUnavailableTest extends TestCase {
	#[Test]
	public function missing_webhooks_addon_disables_the_switch_and_never_publishes_or_provisions(): void {
		define( 'AGEND_TEST_NO_WEBHOOKS', true );
		require_once __DIR__ . '/fixtures/workflows-stubs.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/integrations/gravity-forms/class-agend-apps-workflows-connection.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/integrations/gravity-forms/class-agend-apps-workflows.php';
		$form = array( 'id' => 12, 'title' => 'Application', Workflows::SWITCH_KEY => true );
		GFAPI::$forms[12] = array( 'id' => 12 );
		$sections = Workflows::form_settings_fields( array(), $form );
		self::assertTrue( $sections['agend_workflows']['fields'][0]['disabled'] );
		self::assertStringContainsString( 'Webhooks add-on must be active', $sections['agend_workflows']['fields'][0]['description'] );
		self::assertFalse( Workflows::normalise_switch( $form )[ Workflows::SWITCH_KEY ] );
		Workflows::save_form( $form );
		self::assertSame( array(), Agend_Test_WP::$requests );
		self::assertSame( array(), GFAPI::$feeds );
		GFAPI::$forms[12] = $form;
		$form[ Workflows::SWITCH_KEY ] = false;
		self::assertTrue( Workflows::normalise_switch( $form )[ Workflows::SWITCH_KEY ] );
	}
}
