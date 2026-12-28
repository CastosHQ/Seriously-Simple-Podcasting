<?php

namespace Tests\WPUnit;

class DownloadRouteSignal extends \RuntimeException {
	public $details;

	public function __construct( $type, $details = null ) {
		parent::__construct( $type );
		$this->details = $details;
	}
}
