<?php namespace ProcessWire;

// Minimal stand-ins for ProcessWire core classes and functions, only as far as the unit tests need them.
// Tests put API variables ("fuel") into $GLOBALS['fpd_test_fuel'], e.g. ['database' => new \PDO('sqlite::memory:')].

if(!class_exists('ProcessWire\\Wire')) {
	class Wire {
		public function __construct() {}

		/** Fake of wire(): returns the fuel set by the test; wire($object) returns the object (as in ProcessWire) */
		public function wire($name = null) {
			if(is_object($name)) return $name;
			$fuel = $GLOBALS['fpd_test_fuel'] ?? array();
			if($name === null) return (object) $fuel;
			return $fuel[$name] ?? null;
		}

		/** Translation function of Wire: the text itself */
		public function _($text) {
			return $text;
		}

		/** Plural translation of Wire */
		public function _n($textSingular, $textPlural, $count) {
			return $count == 1 ? $textSingular : $textPlural;
		}
	}
}
if(!class_exists('ProcessWire\\WireData')) {
	class WireData extends Wire {
		protected $data = array();
		public function set($key, $value) { $this->data[$key] = $value; return $this; }
		public function get($key) { return $this->data[$key] ?? null; }
		public function __get($key) { return $this->get($key); }
		public function __set($key, $value) { $this->set($key, $value); }
	}
}
if(!interface_exists('ProcessWire\\Module')) {
	interface Module {}
	interface ConfigurableModule {}
}
if(!class_exists('ProcessWire\\Process')) {
	class Process extends WireData {}
}
if(!class_exists('ProcessWire\\Page')) {
	/** A page: values are set by the tests, getUnformatted() returns the same values */
	class Page extends WireData {
		public function __construct(array $data = array()) {
			$this->data = array_merge(array('id' => 0, 'template' => (object) array('name' => '')), $data);
		}
		public function getUnformatted($key) { return $this->get($key); }
		public function isUnpublished() { return (bool) ($this->data['unpublished'] ?? false); }
	}
	class NullPage extends Page {}
	class PageArray extends WireData {}
}
if(!class_exists('ProcessWire\\HookEvent')) {
	/** A hook call: the object it is about, its arguments and the value that is returned */
	class HookEvent {
		public $object = null;
		public $return = null;
		public $args = array();
		public function arguments($n = null) {
			if($n === null) return $this->args;
			return $this->args[$n] ?? null;
		}
	}
}
if(!class_exists('ProcessWire\\Inputfield')) {
	class Inputfield {
		const collapsedNo = 0;
		const collapsedBlank = 2;
		const collapsedNoLocked = 6;
	}
}
if(!class_exists('ProcessWire\\FieldtypeTextarea')) {
	class FieldtypeTextarea { const contentTypeHTML = 1; }
}
if(!class_exists('ProcessWire\\FieldtypeFile')) {
	class FieldtypeFile { const outputFormatSingle = 2; }
}
if(!class_exists('ProcessWire\\FieldtypePage')) {
	class FieldtypePage { const derefAsPageArray = 0; const derefAsPageOrNullPage = 2; }
}
if(!function_exists('ProcessWire\\__')) {
	function __($text, $textdomain = null) {
		return $text;
	}
}
