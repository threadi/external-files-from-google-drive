<?php
/**
 * Tests for the complete connection test of Google Drive.
 *
 * @package external-files-from-google-drive
 */

namespace ExternalFilesFromGoogleDrive\Tests\Unit\GoogleDrive;

use ExternalFilesFromGoogleDrive\GoogleDrive;
use ExternalFilesFromGoogleDrive\Tests\externalFilesFromGoogleDriveTests;

/**
 * Object to test the connection test of Google Drive.
 */
class ConnectionTest extends externalFilesFromGoogleDriveTests {
	/**
	 * The URL for uploads.
	 *
	 * @var string
	 */
	private string $upload_url = 'https://www.googleapis.com/upload/drive/v3/files';

	/**
	 * Cleanup after each test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		GoogleDrive::get_instance()->set_connection_test_directory( '' );
		parent::tear_down();
	}

	/**
	 * Add the responses for the upload and the deletion of the test file.
	 *
	 * @param bool $is_public Whether the file is public.
	 *
	 * @return void
	 */
	private function add_file_responses( bool $is_public ): void {
		$this->add_google_response( 'POST', $this->upload_url, 200, array( 'id' => 'testfile1' ), array( 'uploadType' => 'multipart' ) );
		$this->add_google_response( 'GET', 'files/testfile1/permissions', 200, array( 'permissions' => $is_public ? array( array( 'type' => 'anyone', 'role' => 'reader' ) ) : array() ) );
		$this->add_google_response( 'GET', 'files/testfile1', 200, $this->call_method( GoogleDrive::get_instance(), 'get_connection_test_file_content' ), array( 'alt' => 'media' ) );
		$this->add_google_response( 'DELETE', 'files/testfile1', 204 );
		$this->add_google_response( 'GET', 'about', 200, array( 'storageQuota' => array( 'limit' => (string) ( 15 * GB_IN_BYTES ), 'usage' => (string) ( 5 * GB_IN_BYTES ) ) ) );
	}

	/**
	 * Test the connection test in a folder.
	 *
	 * @return void
	 */
	public function test_connection_test(): void {
		$this->connect();
		$this->add_google_response( 'GET', 'files', 200, array( 'files' => array() ), array( 'q' => "'folder1' in parents" ) );
		$this->add_file_responses( true );
		GoogleDrive::get_instance()->set_connection_test_directory( 'folder1/' );

		$steps = array_column( GoogleDrive::get_instance()->run_connection_test(), null, 'name' );

		$this->assertTrue( GoogleDrive::get_instance()->supports_connection_test() );
		foreach ( $steps as $step ) {
			$this->assertTrue( $step['success'], $step['title'] . ': ' . $step['message'] );
		}

		// the file is uploaded into the folder.
		$requests = $this->get_google_requests();
		$this->assertEquals( array( 'GET', 'POST', 'GET', 'GET', 'DELETE', 'GET' ), array_column( $requests, 'method' ) );
		$this->assertStringContainsString( '"parents":["folder1"]', $requests[1]['body'] );
	}

	/**
	 * Test the connection test with a file, which is not public.
	 *
	 * @return void
	 */
	public function test_connection_test_with_private_file(): void {
		$this->connect();
		$this->add_google_response( 'GET', 'files', 200, array( 'files' => array() ) );
		$this->add_file_responses( false );

		$steps = array_column( GoogleDrive::get_instance()->run_connection_test(), null, 'name' );

		$this->assertTrue( $steps['upload']['success'] );
		$this->assertFalse( $steps['public']['success'] );
		$this->assertTrue( $steps['delete']['success'] );

		// without folder no parents are used.
		$this->assertStringNotContainsString( 'parents', $this->get_google_requests()[1]['body'] );
	}

	/**
	 * Test the connection test with errors.
	 *
	 * @return void
	 */
	public function test_connection_test_with_errors(): void {
		$this->connect();
		$this->add_google_response( 'GET', 'files', 403, array( 'error' => array( 'code' => 403, 'message' => 'Forbidden' ) ) );

		$steps = array_column( GoogleDrive::get_instance()->run_connection_test(), null, 'name' );

		$this->assertFalse( $steps['list']['success'] );
		$this->assertStringContainsString( 'could not be read', $steps['list']['message'] );
		$this->assertTrue( $steps['upload']['skipped'] );
	}

	/**
	 * Test the connection test without connection to Google Drive.
	 *
	 * @return void
	 */
	public function test_connection_test_without_connection(): void {
		$this->do_login();
		$this->set_mode( 'global' );

		$steps = array_column( GoogleDrive::get_instance()->run_connection_test(), null, 'name' );

		$this->assertFalse( $steps['login']['success'] );
		$this->assertStringContainsString( 'not connected', $steps['login']['message'] );
	}

	/**
	 * Test the global actions offer the connection test.
	 *
	 * @return void
	 */
	public function test_global_actions(): void {
		$this->connect();
		$actions = $this->call_method( GoogleDrive::get_instance(), 'get_global_actions' );
		$this->assertContains( 'Run connection test', array_column( $actions, 'label' ) );
	}

	/**
	 * Test the connection test, if Google Drive declines the token or the upload.
	 *
	 * @return void
	 */
	public function test_connection_test_names_the_reason(): void {
		// the token is not valid anymore.
		$this->connect();
		$this->add_google_response( 'GET', 'files', 401, array( 'error' => array( 'code' => 401, 'message' => 'Invalid Credentials' ) ) );
		$steps = array_column( GoogleDrive::get_instance()->run_connection_test(), null, 'name' );
		$this->assertTrue( $steps['connect']['success'] );
		$this->assertFalse( $steps['login']['success'] );
		$this->assertStringContainsString( 'Invalid Credentials', $steps['login']['details'] );
		$this->assertStringContainsString( 'again in the settings', $steps['login']['hint'] );
	}

	/**
	 * Test the connection test, if Google Drive accepts the connection, but does not answer.
	 *
	 * @return void
	 */
	public function test_connection_test_without_answer(): void {
		$this->connect();
		$this->add_google_response( 'GET', 'files', 0 );
		$steps = array_column( GoogleDrive::get_instance()->run_connection_test(), null, 'name' );
		$this->assertFalse( $steps['connect']['success'] );
		$this->assertStringContainsString( 'could not be reached', $steps['connect']['message'] );
	}

	/**
	 * Test the connection test without the permission to upload: an existing file is downloaded, no document of Google.
	 *
	 * @return void
	 */
	public function test_connection_test_reads_existing_file(): void {
		$this->connect();
		$files = array(
			array(
				'id'   => 'document1',
				'name' => 'Document',
			),
			array(
				'id'   => 'file1',
				'name' => 'image.jpg',
				'size' => '50',
			),
		);
		$this->add_google_response( 'GET', 'files', 200, array( 'files' => $files ) );
		$this->add_google_response( 'POST', $this->upload_url, 403, array( 'error' => array( 'code' => 403, 'message' => 'Forbidden' ) ), array( 'uploadType' => 'multipart' ) );
		$this->add_google_response( 'GET', 'files/file1', 200, 'content', array( 'alt' => 'media' ) );
		$this->add_google_response( 'GET', 'about', 200, array( 'storageQuota' => array( 'usage' => '5' ) ) );

		$steps = array_column( GoogleDrive::get_instance()->run_connection_test(), null, 'name' );

		$this->assertFalse( $steps['upload']['success'] );
		$this->assertTrue( $steps['download']['success'], $steps['download']['message'] );
		$this->assertStringContainsString( 'image.jpg', $steps['download']['message'] );

		// accounts without limit are not checked.
		$this->assertArrayNotHasKey( 'space', $steps );
	}
}
