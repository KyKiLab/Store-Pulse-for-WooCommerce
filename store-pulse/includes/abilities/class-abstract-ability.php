<?php
/**
 * Shared base for Store Pulse abilities.
 *
 * @package StorePulse
 */

declare( strict_types=1 );

namespace StorePulse\Abilities;

use WP_Ability;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the rules every Store Pulse ability shares: the category, the
 * permission check, the read-only annotations and the REST and MCP exposure.
 *
 * A concrete ability only declares its name, texts, schemas and `run()` logic.
 */
abstract class Abstract_Ability {

	/**
	 * Slug of the ability category all Store Pulse abilities belong to.
	 */
	public const CATEGORY = 'store-pulse';

	/**
	 * Capability a user needs to run any Store Pulse ability.
	 */
	public const CAPABILITY = 'manage_woocommerce';

	/**
	 * Returns the ability name, for example `store-pulse/stuck-orders`.
	 *
	 * @return lowercase-string&non-falsy-string
	 */
	abstract public function get_name(): string;

	/**
	 * Returns the human-readable label.
	 */
	abstract protected function get_label(): string;

	/**
	 * Returns the description agents read to decide when to use the ability.
	 */
	abstract protected function get_description(): string;

	/**
	 * Returns the JSON Schema properties of the input object, keyed by field name.
	 *
	 * Every property must declare a `default`, because all input is optional.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	abstract protected function get_input_properties(): array;

	/**
	 * Returns the JSON Schema of the result.
	 *
	 * @return array<string, mixed>
	 */
	abstract protected function get_output_schema(): array;

	/**
	 * Computes the result for validated input with defaults applied.
	 *
	 * Implementations must only read store data.
	 *
	 * @param array<string, mixed> $input Validated input with defaults applied.
	 * @return array<string, mixed>|WP_Error
	 */
	abstract protected function run( array $input );

	/**
	 * Registers the ability with the Abilities API.
	 *
	 * Must be called on the `wp_abilities_api_init` action.
	 */
	public function register(): ?WP_Ability {
		return wp_register_ability( $this->get_name(), $this->get_registration_args() );
	}

	/**
	 * Returns the arguments passed to `wp_register_ability()`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_registration_args(): array {
		return array(
			'label'               => $this->get_label(),
			'description'         => $this->get_description(),
			'category'            => self::CATEGORY,
			'input_schema'        => $this->get_input_schema(),
			'output_schema'       => $this->get_output_schema(),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'check_permission' ),
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
			),
		);
	}

	/**
	 * Returns the full input schema.
	 *
	 * The top-level `default` lets callers run the ability with no input at all.
	 *
	 * @return array<string, mixed>
	 */
	public function get_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => $this->get_input_properties(),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * Whether the current user may run the ability.
	 */
	public function check_permission(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * Execute callback: applies defaults and types to the input, then runs the ability.
	 *
	 * The Abilities API has already validated the input against the schema.
	 *
	 * @param mixed $input Raw input, already validated by the Abilities API.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute( $input = null ) {
		return $this->run( $this->prepare_input( $input ) );
	}

	/**
	 * Applies schema defaults and casts values to their schema types.
	 *
	 * REST query parameters arrive as strings, so `"48"` must become `48`.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	protected function prepare_input( $input ): array {
		$input    = is_object( $input ) ? get_object_vars( $input ) : (array) $input;
		$prepared = array();

		foreach ( $this->get_input_properties() as $name => $schema ) {
			$prepared[ $name ] = array_key_exists( $name, $input )
				? rest_sanitize_value_from_schema( $input[ $name ], $schema, $name )
				: $schema['default'];
		}

		return $prepared;
	}
}
