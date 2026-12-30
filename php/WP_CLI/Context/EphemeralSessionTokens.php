<?php

namespace WP_CLI\Context;

use WP_User_Meta_Session_Tokens;

/**
 * In-memory session token overlay used by `WP_CLI\Context\Admin` via WordPress
 * Core's `session_token_manager` filter.
 *
 * Keeps WP-CLI's synthetic admin session token purely in memory so admin-context
 * CLI invocations avoid writing and deleting `wp_usermeta` rows on every boot
 * while preserving full `wp_validate_auth_cookie()` compatibility across both
 * cold runs and forked worker children.
 */
final class EphemeralSessionTokens extends WP_User_Meta_Session_Tokens {

	/**
	 * Ephemeral sessions indexed by user ID => verifier => session payload.
	 *
	 * @var array<int, array<string, array<string, mixed>>>
	 */
	private static $ephemeral = [];

	/**
	 * Whether newly created sessions on this manager instance should be stored
	 * purely in memory.
	 *
	 * Scoped per instance so callbacks triggered during `create()` (such as
	 * `attach_session_information`) that obtain another manager instance still
	 * persist mutations normally.
	 *
	 * @var bool
	 */
	private $capturing = false;

	/**
	 * Enables or disables capturing newly created tokens into memory only for
	 * this manager instance.
	 *
	 * @param bool $capturing Whether to capture new tokens in memory.
	 * @return void
	 */
	public function set_capturing( $capturing ) {
		$this->capturing = (bool) $capturing;
	}

	/**
	 * Destroys all sessions for all users, clearing both the in-memory overlay
	 * and persistent user meta sessions.
	 *
	 * @return void
	 */
	public static function drop_sessions() {
		self::$ephemeral = [];

		parent::drop_sessions();
	}

	/**
	 * Retrieves all sessions for the user (persistent + ephemeral).
	 *
	 * @return array<mixed>
	 */
	protected function get_sessions() {
		$sessions = parent::get_sessions();
		if ( ! is_array( $sessions ) ) {
			$sessions = [];
		}

		$user_id = (int) $this->user_id;
		if ( ! empty( self::$ephemeral[ $user_id ] ) ) {
			foreach ( self::$ephemeral[ $user_id ] as $verifier => $session ) {
				if ( $this->is_still_valid( $session ) ) {
					$sessions[ $verifier ] = $session;
				}
			}
		}

		return $sessions;
	}

	/**
	 * Retrieves a session by verifier.
	 *
	 * @param string $verifier Session verifier hash.
	 * @return array<string, mixed>|null
	 */
	protected function get_session( $verifier ) {
		$user_id = (int) $this->user_id;
		if ( isset( self::$ephemeral[ $user_id ][ $verifier ] ) ) {
			$session = self::$ephemeral[ $user_id ][ $verifier ];
			return $this->is_still_valid( $session ) ? $session : null;
		}

		return parent::get_session( $verifier );
	}

	/**
	 * Updates or deletes a session by verifier.
	 *
	 * @param string           $verifier Session verifier hash.
	 * @param array<mixed>|null $session  Session payload, or null to destroy.
	 * @return void
	 */
	protected function update_session( $verifier, $session = null ) {
		$user_id = (int) $this->user_id;
		if ( $this->capturing || isset( self::$ephemeral[ $user_id ][ $verifier ] ) ) {
			if ( null === $session ) {
				unset( self::$ephemeral[ $user_id ][ $verifier ] );
			} else {
				/** @var array<string, mixed> $session */
				self::$ephemeral[ $user_id ][ $verifier ] = $session;
			}
			return;
		}

		parent::update_session( $verifier, $session );
	}

	/**
	 * Persists user sessions to user meta, stripping any ephemeral tokens first
	 * so updating or destroying another session never leaks the ephemeral token
	 * into `wp_usermeta`.
	 *
	 * @param array<mixed> $sessions Sessions map to persist.
	 * @return void
	 */
	protected function update_sessions( $sessions ) {
		$user_id = (int) $this->user_id;
		if ( ! empty( self::$ephemeral[ $user_id ] ) && is_array( $sessions ) ) {
			foreach ( self::$ephemeral[ $user_id ] as $ephemeral_verifier => $ephemeral_session ) {
				unset( $sessions[ $ephemeral_verifier ], $ephemeral_session );
			}
		}

		parent::update_sessions( $sessions );
	}

	/**
	 * Destroys all sessions except the specified verifier.
	 *
	 * @param string $verifier Verifier to keep.
	 * @return void
	 */
	protected function destroy_other_sessions( $verifier ) {
		$user_id = (int) $this->user_id;
		if ( isset( self::$ephemeral[ $user_id ] ) ) {
			if ( isset( self::$ephemeral[ $user_id ][ $verifier ] ) ) {
				self::$ephemeral[ $user_id ] = [ $verifier => self::$ephemeral[ $user_id ][ $verifier ] ];
			} else {
				unset( self::$ephemeral[ $user_id ] );
			}
		}

		parent::destroy_other_sessions( $verifier );
	}

	/**
	 * Destroys all sessions for the user.
	 *
	 * @return void
	 */
	protected function destroy_all_sessions() {
		$user_id = (int) $this->user_id;
		unset( self::$ephemeral[ $user_id ] );

		parent::destroy_all_sessions();
	}
}
