<?php
/**
 * Core tools: confirm a change, undo, activity.
 */

defined( 'ABSPATH' ) || exit;

class Site_Agent_Core_Abilities {

	public static function register_category(): void {
		wp_register_ability_category(
			'site-agent',
			array(
				'label'       => 'Site Agent',
				'description' => 'Find and edit page content, upload images, confirm and undo changes.',
			)
		);
	}

	public static function can_use(): bool {
		return current_user_can( 'site_agent_edit' );
	}

	public static function readonly_meta(): array {
		return array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) );
	}

	public static function register(): void {
		wp_register_ability(
			'site-agent/confirm-change',
			array(
				'label'               => 'Confirm a change',
				'description'         => 'Apply a change that was waiting for the user\'s OK. Only call this after the user clearly agreed to the preview you showed them.',
				'category'            => 'site-agent',
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'confirm_token' ),
					'properties'           => array(
						'confirm_token' => array( 'type' => 'string', 'maxLength' => 64 ),
					),
				),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'execute_callback'    => static fn( $in ) => Site_Agent_Policy::confirm( (string) $in['confirm_token'] ),
				// Readonly from the policy's point of view: the confirmed ability is logged itself.
				'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => false ) ),
			)
		);

		wp_register_ability(
			'site-agent/undo',
			array(
				'label'               => 'Undo a change',
				'description'         => 'Undo one earlier change by its log_id (returned by every change, or from site-agent-get-activity). Refuses if the same thing was changed again afterwards.',
				'category'            => 'site-agent',
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'log_id' ),
					'properties'           => array(
						'log_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					),
				),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'execute_callback'    => static fn( $in ) => Site_Agent_Log::undo( (int) $in['log_id'] ),
				'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => false ) ),
			)
		);

		wp_register_ability(
			'site-agent/get-activity',
			array(
				'label'               => 'Recent changes',
				'description'         => 'List recent changes made through the agent (yours, or everyone\'s for administrators), with log ids for undo.',
				'category'            => 'site-agent',
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10 ),
					),
				),
				'permission_callback' => array( __CLASS__, 'can_use' ),
				'execute_callback'    => static function ( $in ) {
					$user = current_user_can( 'site_agent_manage' ) ? null : get_current_user_id();
					$rows = Site_Agent_Log::recent( $user, (int) ( $in['limit'] ?? 10 ) );
					return array( 'changes' => array_map( array( 'Site_Agent_Log', 'to_public' ), $rows ) );
				},
				'meta'                => self::readonly_meta(),
			)
		);
	}
}
