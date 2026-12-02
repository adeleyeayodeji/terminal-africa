<?php

/**
 * Class VersionHeaderTest
 *
 * @package Terminal_Africa
 */

use App\Terminal\Core\TerminalRequests;

/**
 * The version sent in x-terminal-wp-version must match the plugin header.
 */
class VersionHeaderTest extends WP_UnitTestCase
{
	public function test_version_constant_matches_plugin_header()
	{
		$header = get_file_data(dirname(__DIR__) . '/terminal-africa.php', array('Version' => 'Version'));
		$this->assertSame($header['Version'], TERMINAL_AFRICA_PLUGIN_VERSION);
		$this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', TERMINAL_AFRICA_PLUGIN_VERSION);
	}

	public function test_request_headers()
	{
		$headers = TerminalRequests::with_headers(array('Authorization' => 'Bearer test'));
		$this->assertSame('wordpress', $headers['x-terminal-source']);
		$this->assertSame(TERMINAL_AFRICA_PLUGIN_VERSION, $headers['x-terminal-wp-version']);
		$this->assertSame('Bearer test', $headers['Authorization']);
	}
}
