<?php

use WP_CLI\DocParser;
use WP_CLI\SynopsisParser;
use WP_CLI\Tests\TestCase;

class DocParserTest extends TestCase {

	public function test_empty(): void {
		$doc = new DocParser( '' );

		$this->assertSame( '', $doc->get_shortdesc() );
		$this->assertSame( '', $doc->get_longdesc() );
		$this->assertSame( '', $doc->get_synopsis() );
		$this->assertSame( '', $doc->get_tag( 'alias' ) );
	}

	public function test_only_tags(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * @alias rock-on
 * @subcommand revoke-md5-passwords
 */
EOB
		);

		$this->assertSame( '', $doc->get_shortdesc() );
		$this->assertSame( '', $doc->get_longdesc() );
		$this->assertSame( '', $doc->get_synopsis() );
		$this->assertSame( '', $doc->get_tag( 'foo' ) );
		$this->assertSame( 'rock-on', $doc->get_tag( 'alias' ) );
		$this->assertSame( 'revoke-md5-passwords', $doc->get_tag( 'subcommand' ) );
	}

	public function test_no_longdesc(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Rock and roll!
 * @alias rock-on
 */
EOB
		);

		$this->assertSame( 'Rock and roll!', $doc->get_shortdesc() );
		$this->assertSame( '', $doc->get_longdesc() );
		$this->assertSame( '', $doc->get_synopsis() );
		$this->assertSame( 'rock-on', $doc->get_tag( 'alias' ) );
	}

	public function test_complete(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Rock and roll!
 *
 * ## OPTIONS
 *
 * <genre>...
 * : Start with one or more genres.
 *
 * --volume=<number>
 * : Sets the volume.
 *
 * --artist=<artist-name>
 * : Limit to a specific artist.
 *
 * ## EXAMPLES
 *
 * wp rock-on --volume=11
 *
 * @synopsis [--volume=<number>]
 * @alias rock-on
 */
EOB
		);

		$this->assertSame( 'Rock and roll!', $doc->get_shortdesc() );
		$this->assertSame( '[--volume=<number>]', $doc->get_synopsis() );
		$this->assertSame( 'Start with one or more genres.', $doc->get_arg_desc( 'genre' ) );
		$this->assertSame( 'Sets the volume.', $doc->get_param_desc( 'volume' ) );
		$this->assertSame( 'rock-on', $doc->get_tag( 'alias' ) );

		$longdesc = <<<'EOB'
## OPTIONS

<genre>...
: Start with one or more genres.

--volume=<number>
: Sets the volume.

--artist=<artist-name>
: Limit to a specific artist.

## EXAMPLES

wp rock-on --volume=11
EOB;
		$this->assertSame( $longdesc, $doc->get_longdesc() );
	}

	public function test_desc_parses_yaml(): void {
		$longdesc = <<<'EOB'
Play some music loudly

```
# Here's an example of how you might run the command
wp rock-on electronic --volume=11
```

## OPTIONS

<genre>...
: Start with one or more genres.
---
options:
  - rock
  - electronic
default: rock
---

--volume=<number>
: Sets the volume.
---
default: 10
---

--artist=<artist-name>
: Limit to a specific artist.

## EXAMPLES

wp rock-on electronic --volume=11

EOB;

		$doc = new DocParser( $longdesc );
		$this->assertSame( 'Start with one or more genres.', $doc->get_arg_desc( 'genre' ) );
		$this->assertSame( 'Sets the volume.', $doc->get_param_desc( 'volume' ) );

		$expected = [
			'options' => [ 'rock', 'electronic' ],
			'default' => 'rock',
		];
		$this->assertEquals( $expected, $doc->get_arg_args( 'genre' ) );

		$expected = [
			'default' => 10,
		];
		$this->assertEquals( $expected, $doc->get_param_args( 'volume' ) );

		$this->assertNull( $doc->get_param_args( 'artist' ) );
	}

	public function test_desc_doesnt_parse_far_params_yaml(): void {
		$longdesc = <<<'EOB'
## OPTIONS

<hook>
: The name of the action or filter.

[--format=<format>]
: List callbacks as a table, JSON, CSV, or YAML.
---
default: table
options:
  - table
  - json
  - csv
  - yaml
---
EOB;

		$doc = new DocParser( $longdesc );

		$expected = [
			'default' => 'table',
			'options' => [ 'table', 'json', 'csv', 'yaml' ],
		];
		$this->assertEquals( $expected, $doc->get_param_args( 'format' ) );
		$this->assertNull( $doc->get_arg_args( 'hook' ) );
	}

	public function test_desc_doesnt_parse_far_args_yaml(): void {
		$longdesc = <<<'EOB'
## OPTIONS

<hook>
: The name of the action or filter.

<format>
: List callbacks as a table, JSON, CSV, or YAML.
---
default: table
options:
  - table
  - json
  - csv
  - yaml
---
EOB;

		$doc = new DocParser( $longdesc );

		$expected = [
			'default' => 'table',
			'options' => [ 'table', 'json', 'csv', 'yaml' ],
		];
		$this->assertEquals( $expected, $doc->get_arg_args( 'format' ) );
		$this->assertNull( $doc->get_arg_args( 'hook' ) );
	}

	public function test_get_deprecation_message(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Old command.
 *
 * @deprecated Use `wp site switch-language` instead.
 */
EOB
		);

		$this->assertTrue( $doc->has_tag( 'deprecated' ) );
		$this->assertSame( 'Use `wp site switch-language` instead.', $doc->get_deprecation_message() );

		$doc_bare = new DocParser(
			<<<'EOB'
/**
 * Bare deprecated command.
 *
 * @deprecated
 * @when before_wp_load
 */
EOB
		);

		$this->assertTrue( $doc_bare->has_tag( 'deprecated' ) );
		$this->assertSame( '', $doc_bare->get_deprecation_message() );
	}

	public function test_get_deprecated_assoc_args(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Command with deprecated arguments.
 *
 * ## OPTIONS
 *
 * [--old=<old>]
 * : Old parameter.
 * ---
 * deprecated: Use `--new` instead.
 * ---
 *
 * [--active=<active>]
 * : Active parameter.
 *
 * [--empty-dep=<empty>]
 * : Empty deprecation.
 * ---
 * deprecated: ''
 * ---
 *
 * [--disabled-dep=<disabled>]
 * : Explicitly not deprecated.
 * ---
 * deprecated: false
 * ---
 */
EOB
		);

		// `--disabled-dep` opts out via `deprecated: false` and must be omitted from the result.
		$synopsis = '[--old=<old>] [--active=<active>] [--empty-dep=<empty>] [--disabled-dep=<disabled>]';
		$expected = [
			'old'       => 'Use `--new` instead.',
			'empty-dep' => '',
		];

		$this->assertEquals( $expected, DocParser::get_deprecated_assoc_args( $synopsis, $doc ) );
		$this->assertEquals( $expected, DocParser::get_deprecated_assoc_args( SynopsisParser::parse( $synopsis ), $doc ) );
		$this->assertEquals( [], DocParser::get_deprecated_assoc_args( '', $doc ) );
		$this->assertEquals( [], DocParser::get_deprecated_assoc_args( $synopsis, null ) );
	}

	public function test_param_with_optional_value(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Rock and roll!
 *
 * ## OPTIONS
 *
 * [--volume[=<level>]]
 * : How loud to play it.
 * ---
 * default: quiet
 * options:
 *   - quiet
 *   - loud
 * ---
 *
 * [--volume-boost=<db>]
 * : Extra decibels.
 * ---
 * default: 0
 * ---
 */
EOB
		);

		$this->assertSame( 'How loud to play it.', $doc->get_param_desc( 'volume' ) );

		$expected = [
			'default' => 'quiet',
			'options' => [ 'quiet', 'loud' ],
		];
		$this->assertEquals( $expected, $doc->get_param_args( 'volume' ) );

		// A parameter whose name merely starts with another one must not be picked up.
		$this->assertSame( 'Extra decibels.', $doc->get_param_desc( 'volume-boost' ) );
		$this->assertEquals( [ 'default' => 0 ], $doc->get_param_args( 'volume-boost' ) );
	}

	public function test_param_with_optional_value_is_never_confused_with_prefix(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Rock and roll!
 *
 * ## OPTIONS
 *
 * [--volume-boost[=<db>]]
 * : Extra decibels.
 * ---
 * default: 3
 * ---
 */
EOB
		);

		$this->assertNull( $doc->get_param_args( 'volume' ) );
		$this->assertSame( '', $doc->get_param_desc( 'volume' ) );
	}

	public function test_param_with_aliases(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Rock and roll!
 *
 * ## OPTIONS
 *
 * [--password|pass=<password>]
 * : The password.
 * ---
 * sensitive: true
 * ---
 *
 * [--volume|vol|v[=<level>]]
 * : How loud to play it.
 * ---
 * default: quiet
 * options:
 *   - quiet
 *   - loud
 * ---
 *
 * [--volume-boost|boost=<db>]
 * : Extra decibels.
 * ---
 * default: 0
 * ---
 */
EOB
		);

		$this->assertSame( 'The password.', $doc->get_param_desc( 'password' ) );
		$this->assertEquals( [ 'sensitive' => true ], $doc->get_param_args( 'password' ) );

		$this->assertSame( 'How loud to play it.', $doc->get_param_desc( 'volume' ) );
		$expected = [
			'default' => 'quiet',
			'options' => [ 'quiet', 'loud' ],
		];
		$this->assertEquals( $expected, $doc->get_param_args( 'volume' ) );

		$this->assertSame( 'Extra decibels.', $doc->get_param_desc( 'volume-boost' ) );
		$this->assertEquals( [ 'default' => 0 ], $doc->get_param_args( 'volume-boost' ) );

		// An alias is not a parameter of its own.
		$this->assertNull( $doc->get_param_args( 'pass' ) );
		$this->assertSame( '', $doc->get_param_desc( 'vol' ) );

		// A parameter whose name merely starts with another one must not be picked up.
		$doc = new DocParser(
			<<<'EOB'
/**
 * Rock and roll!
 *
 * ## OPTIONS
 *
 * [--volume-boost|boost=<db>]
 * : Extra decibels.
 * ---
 * default: 3
 * ---
 */
EOB
		);

		$this->assertNull( $doc->get_param_args( 'volume' ) );
		$this->assertSame( '', $doc->get_param_desc( 'volume' ) );
	}

	public function test_get_deprecated_assoc_args_with_optional_value(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Command with a deprecated argument that takes an optional value.
 *
 * ## OPTIONS
 *
 * [--old[=<old>]]
 * : Old parameter.
 * ---
 * deprecated: Use `--new` instead.
 * ---
 */
EOB
		);

		$synopsis = '[--old[=<old>]]';
		$expected = [ 'old' => 'Use `--new` instead.' ];

		$this->assertEquals( $expected, DocParser::get_deprecated_assoc_args( $synopsis, $doc ) );
		$this->assertEquals( $expected, DocParser::get_deprecated_assoc_args( SynopsisParser::parse( $synopsis ), $doc ) );
	}

	public function test_yaml_block_stops_at_closing_delimiter(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Command with text immediately after YAML block.
 *
 * ## OPTIONS
 *
 * [--format=<format>]
 * : Output format.
 * ---
 * default: table
 * options:
 *   - table
 *   - json
 * ---
 * Note: JSON output is compact.
 * [--other=<other>]
 * : Another option without a blank line.
 */
EOB
		);

		$this->assertSame(
			[
				'default' => 'table',
				'options' => [ 'table', 'json' ],
			],
			$doc->get_param_args( 'format' )
		);
	}

	public function test_get_arg_desc_and_args_with_required_and_pipe_names(): void {
		$doc = new DocParser(
			<<<'EOB'
/**
 * Command with required and pipe-separated positional arguments.
 *
 * ## OPTIONS
 *
 * <simple>
 * : A required positional argument.
 *
 * <plugin|zip>
 * : One or more plugins to install.
 * ---
 * default: hello-dolly
 * ---
 */
EOB
		);

		$this->assertSame( 'A required positional argument.', $doc->get_arg_desc( 'simple' ) );
		$this->assertSame( 'One or more plugins to install.', $doc->get_arg_desc( 'plugin|zip' ) );
		$this->assertSame( [ 'default' => 'hello-dolly' ], $doc->get_arg_args( 'plugin|zip' ) );
		$this->assertNull( $doc->get_arg_args( 'plugin' ) );
	}
}
