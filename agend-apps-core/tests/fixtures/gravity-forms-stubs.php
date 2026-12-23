<?php
/** Minimal feed framework contract for isolated integration tests. */

class GFForms {}

class GFFeedAddOn {
	public array $feeds = array();
	public array $notes = array();
	public function init() {}
	public function get_feeds( $form_id ) { return $this->feeds; }
	public function add_note( $entry_id, $note ) { $this->notes[] = array( $entry_id, $note ); }
	public function maybe_process_feed( $entry, $form ) {
		if ( ( $entry['status'] ?? '' ) === 'spam' ) { return $entry; }
		foreach ( $this->feeds as $feed ) {
			if ( empty( $feed['is_active'] ) || ! $this->is_feed_condition_met( $feed, $form, $entry ) ) { continue; }
			$entry = $this->process_feed( $feed, $entry, $form );
		}
		return $entry;
	}
	public function is_feed_condition_met( $feed, $form, $entry ) {
		if ( empty( $feed['meta']['feed_condition_conditional_logic'] ) ) { return true; }
		$logic = $feed['meta']['feed_condition_conditional_logic_object']['conditionalLogic'];
		$matches = array_map( static fn( $rule ) => ( $entry[ $rule['fieldId'] ] ?? '' ) === $rule['value'], $logic['rules'] );
		return $logic['logicType'] === 'all' ? ! in_array( false, $matches, true ) : in_array( true, $matches, true );
	}
}
