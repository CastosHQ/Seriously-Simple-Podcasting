<?php

namespace Tests\WPUnit;

/** Requests transport that records actual outbound headers without opening a socket. */
class EpisodeFileChecksTransport {
	public $responses = array();
	public $requests = array();
	public $request_headers = array();
	public $required_cookies = array();

	public function request( $url, $headers, $data, $options ) {
		$this->requests[] = $url;
		$this->request_headers[] = $headers;
		if ( ! isset( $this->responses[ $url ] ) ) {
			throw new \WpOrg\Requests\Exception( 'Unexpected mock transport request', 'unexpected_request' );
		}
		if ( isset( $this->required_cookies[ $url ] ) ) {
			$cookie = '';
			foreach ( $headers as $name => $value ) {
				if ( 0 === strcasecmp( $name, 'Cookie' ) ) {
					$cookie = is_array( $value ) ? implode( '; ', $value ) : $value;
				}
			}
			if ( false === strpos( $cookie, $this->required_cookies[ $url ] ) ) {
				return "HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n";
			}
		}
		return $this->responses[ $url ];
	}
}
