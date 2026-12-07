<?php

namespace WP_CLI\Tests\Traverser;

use WP_CLI\Tests\TestCase;
use WP_CLI\Traverser\RecursiveDataStructureTraverser;

class RecursiveDataStructureTraverserTest extends TestCase {

	public function test_it_can_get_a_top_level_array_value(): void {
		$array = array(
			'foo' => 'bar',
		);

		$traverser = new RecursiveDataStructureTraverser( $array );

		$this->assertEquals( 'bar', $traverser->get( 'foo' ) );
	}

	public function test_it_can_get_a_top_level_object_value(): void {
		$object = (object) array(
			'foo' => 'bar',
		);

		$traverser = new RecursiveDataStructureTraverser( $object );

		$this->assertEquals( 'bar', $traverser->get( 'foo' ) );
	}

	public function test_it_can_get_a_nested_array_value(): void {
		$array = array(
			'foo' => array(
				'bar' => array(
					'baz' => 'value',
				),
			),
		);

		$traverser = new RecursiveDataStructureTraverser( $array );

		$this->assertEquals( 'value', $traverser->get( array( 'foo', 'bar', 'baz' ) ) );
	}

	public function test_it_can_get_a_nested_object_value(): void {
		$object = (object) array(
			'foo' => (object) array(
				'bar' => 'baz',
			),
		);

		$traverser = new RecursiveDataStructureTraverser( $object );

		$this->assertEquals( 'baz', $traverser->get( array( 'foo', 'bar' ) ) );
	}

	public function test_it_can_set_a_nested_array_value(): void {
		$array = array(
			'foo' => array(
				'bar' => 'baz',
			),
		);
		// @phpstan-ignore method.alreadyNarrowedType
		$this->assertSame( 'baz', $array['foo']['bar'] );

		$traverser = new RecursiveDataStructureTraverser( $array );
		$traverser->update( array( 'foo', 'bar' ), 'new' );

		$this->assertSame( 'new', $array['foo']['bar'] );
	}

	public function test_it_can_set_a_nested_object_value(): void {
		$object = (object) array(
			'foo' => (object) array(
				'bar' => 'baz',
			),
		);
		$this->assertSame( 'baz', $object->foo->bar );

		$traverser = new RecursiveDataStructureTraverser( $object );
		$traverser->update( array( 'foo', 'bar' ), 'new' );

		$this->assertSame( 'new', $object->foo->bar );
	}

	public function test_it_can_update_an_integer_object_value(): void {
		$object = (object) array(
			'test_mode' => 0,
		);
		$this->assertSame( 0, $object->test_mode );

		$traverser = new RecursiveDataStructureTraverser( $object );
		$traverser->update( array( 'test_mode' ), 1 );

		$this->assertSame( 1, $object->test_mode );
	}

	public function test_it_can_delete_a_nested_array_value(): void {
		$array = array(
			'foo' => array(
				'bar' => 'baz',
			),
		);
		$this->assertArrayHasKey( 'bar', $array['foo'] );

		$traverser = new RecursiveDataStructureTraverser( $array );
		$traverser->delete( array( 'foo', 'bar' ) );

		$this->assertArrayNotHasKey( 'bar', $array['foo'] );
	}

	public function test_it_can_delete_a_nested_object_value(): void {
		$object = (object) array(
			'foo' => (object) array(
				'bar' => 'baz',
			),
		);
		$this->assertObjectHasProperty( 'bar', $object->foo );

		$traverser = new RecursiveDataStructureTraverser( $object );
		$traverser->delete( array( 'foo', 'bar' ) );

		$this->assertObjectNotHasProperty( 'bar', $object->foo );
	}

	public function test_it_can_insert_a_key_into_a_nested_array(): void {
		$array = array(
			'foo' => array(
				'bar' => 'baz',
			),
		);

		$traverser = new RecursiveDataStructureTraverser( $array );
		$traverser->insert( array( 'foo', 'new' ), 'new value' );

		$this->assertArrayHasKey( 'new', $array['foo'] );
		$this->assertEquals( 'new value', $array['foo']['new'] );
	}

	public function test_it_throws_an_exception_when_attempting_to_create_a_key_on_an_invalid_type(): void {
		$data      = 'a string';
		$traverser = new RecursiveDataStructureTraverser( $data );

		try {
			$traverser->insert( array( 'key' ), 'value' );
		} catch ( \Exception $e ) {
			$this->assertSame( 'a string', $data );
			return;
		}

		$this->fail( 'Failed to assert that an exception was thrown when inserting a key into a string.' );
	}

	public function test_it_handles_numeric_string_keys_for_get_update_insert_and_delete(): void {
		/** @var array<int, string> $array */
		$array = array( 'zero', 'one' );

		$traverser = new RecursiveDataStructureTraverser( $array );

		$this->assertSame( 'zero', $traverser->get( '0' ) );

		$traverser->update( array( '1' ), 'updated' );
		$this->assertSame( 'updated', $array[1] );

		$traverser->insert( array( '2' ), 'two' );
		$this->assertArrayHasKey( 2, $array );
		$this->assertSame( 'two', $array[2] );

		$traverser->delete( array( '0' ) );
		$this->assertArrayNotHasKey( 0, $array );
	}

	public function test_it_can_insert_numeric_string_key_into_empty_array(): void {
		$array     = array();
		$traverser = new RecursiveDataStructureTraverser( $array );

		$traverser->insert( array( '0' ), 'first' );

		$this->assertSame( array( 0 => 'first' ), $array );
	}
}
