<?php
/**
 * File to handle export tasks for Google Drive.
 *
 * @package external-files-from-google-drive
 */

namespace ExternalFilesFromGoogleDrive\GoogleDrive;

// prevent direct access.
defined( 'ABSPATH' ) || exit;

use Exception;
use ExternalFilesFromGoogleDrive\GoogleDrive;
use ExternalFilesInMediaLibrary\ExternalFiles\Export_Base;
use ExternalFilesInMediaLibrary\Plugin\Log;
use ExternalFilesFromGoogleDrive\Dependencies\Google\Http\MediaFileUpload;
use ExternalFilesFromGoogleDrive\Dependencies\Google\Service\Drive;
use ExternalFilesFromGoogleDrive\Dependencies\Google\Service\Drive\DriveFile;
use ExternalFilesFromGoogleDrive\Dependencies\Google\Service\Drive\Permission;
use WP_User;

/**
 * Object for export files to GoogleDrive.
 */
class Export extends Export_Base {
	/**
	 * Instance of actual object.
	 *
	 * @var Export|null
	 */
	private static ?Export $instance = null;

	/**
	 * Constructor, not used as this a Singleton object.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning of this object.
	 *
	 * @return void
	 */
	private function __clone() {}

	/**
	 * Return instance of this object as singleton.
	 *
	 * @return Export
	 */
	public static function get_instance(): Export {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Export a file to this service. Returns the external URL if it was successfully and false if not.
	 *
	 * @param int                 $attachment_id The attachment ID.
	 * @param string              $target The target.
	 * @param array<string,mixed> $credentials The credentials.
	 * @return string|bool
	 */
	public function export_file( int $attachment_id, string $target, array $credentials ): string|bool {
		// get the main object.
		$google_drive_object = GoogleDrive::get_instance();

		// get the file path.
		$file_path = get_attached_file( $attachment_id, true );

		// bail if file path could not be loaded or the file does not exist.
		if ( ! is_string( $file_path ) || ! file_exists( $file_path ) ) {
			// log this event.
			Log::get_instance()->create( __( 'Could not load file path for given attachment ID.', 'external-files-from-google-drive' ), $target, 'error' );

			// do nothing more.
			return false;
		}

		// get the file mime type.
		$mime_type = get_post_mime_type( $attachment_id );

		// bail if mime type could not be loaded.
		if ( ! is_string( $mime_type ) ) {
			return false;
		}

		// get the user, whose connection is used: the owner of the external source.
		$user = $this->get_owner( $attachment_id, $credentials );

		// upload the file.
		$file_id = $this->upload( $file_path, $mime_type, $target, $credentials, $user );

		// bail if it could not be uploaded.
		if ( false === $file_id ) {
			return false;
		}

		// share the file for anyone with the link, if it should be public, otherwise remove it again.
		if ( empty( $credentials['private'] ) && ! $this->share_publicly( $file_id, $target, $user ) ) {
			$this->remove_uploaded_file( $file_id, $target, $user );
			return false;
		}

		// save the used file ID.
		update_post_meta( $attachment_id, 'efml_google_drive_file_id', $file_id );

		// return the internal URL for this file, if it should be saved privately.
		if ( ! empty( $credentials['private'] ) ) {
			return $google_drive_object->get_url_mark() . $file_id;
		}

		// return the public URL for this file.
		return $google_drive_object->get_public_url_for_file_id( $file_id );
	}

	/**
	 * Return the user, whose connection to Google Drive is used for the given file and external source: the owner of
	 * the external source, if each user has its own connection. False to use the connection of the website or of the
	 * actual user.
	 *
	 * @param int                 $attachment_id The attachment ID.
	 * @param array<string,mixed> $credentials   The credentials (with the ID of the external source, if known).
	 *
	 * @return WP_User|false
	 */
	private function get_owner( int $attachment_id, array $credentials ): WP_User|false {
		// get the main object.
		$google_drive_object = GoogleDrive::get_instance();

		// use the owner of the given external source.
		if ( ! empty( $credentials['term_id'] ) ) {
			$user = $google_drive_object->get_owner_of_source( absint( $credentials['term_id'] ) );
			if ( $user instanceof WP_User ) {
				return $user;
			}
		}

		// otherwise the owner of the external sources of the file.
		return $google_drive_object->get_owner_of_file( $attachment_id );
	}

	/**
	 * Share the given file in Google Drive for anyone with the link (as reader), so its public URL could be used.
	 *
	 * @param string        $file_id The ID of the file.
	 * @param string        $target  The target of the file (for the log).
	 * @param WP_User|false $user    The user, whose connection is used.
	 *
	 * @return bool
	 */
	private function share_publicly( string $file_id, string $target, WP_User|false $user ): bool {
		// get the client.
		$client = GoogleDrive::get_instance()->get_client_for_user( $user );

		// bail if client is not a Client object.
		if ( ! $client instanceof \ExternalFilesFromGoogleDrive\Dependencies\Google\Client ) {
			return false;
		}

		// share the file.
		try {
			( new Drive( $client ) )->permissions->create(
				$file_id,
				new Permission(
					array(
						'type' => 'anyone',
						'role' => 'reader',
					)
				)
			);
		} catch ( Exception $e ) {
			// log this event.
			Log::get_instance()->create( __( 'The file could not be shared for anyone with the link in Google Drive, so it would not be public available (e.g. as your Google Workspace does not allow this). Enable "Prevent direct access at the source" for this external source to export files without sharing them. Error:', 'external-files-from-google-drive' ) . ' <code>' . esc_html( $e->getMessage() ) . '</code>', $target, 'error' );

			// return false as the file is not public.
			return false;
		}

		// return true as the file is shared.
		return true;
	}

	/**
	 * Remove a file, which has just been uploaded, but could not be used.
	 *
	 * @param string        $file_id The ID of the file.
	 * @param string        $target  The target of the file (for the log).
	 * @param WP_User|false $user    The user, whose connection is used.
	 *
	 * @return void
	 */
	private function remove_uploaded_file( string $file_id, string $target, WP_User|false $user ): void {
		// get the client.
		$client = GoogleDrive::get_instance()->get_client_for_user( $user );

		// bail if client is not a Client object.
		if ( ! $client instanceof \ExternalFilesFromGoogleDrive\Dependencies\Google\Client ) {
			return;
		}

		// delete the file.
		try {
			( new Drive( $client ) )->files->delete( $file_id );
		} catch ( Exception $e ) {
			// log this event.
			Log::get_instance()->create( __( 'The uploaded file could not be removed from Google Drive again. Please remove it manually. Error:', 'external-files-from-google-drive' ) . ' <code>' . esc_html( $e->getMessage() ) . '</code>', $target, 'error' );
			return;
		}

		// log this event.
		Log::get_instance()->create( __( 'The uploaded file has been removed from Google Drive again, as it could not be used.', 'external-files-from-google-drive' ), $target, 'info', 2 );
	}

	/**
	 * Return whether this service could export the sizes of images.
	 *
	 * Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @return bool
	 */
	public function supports_sizes(): bool {
		return true;
	}

	/**
	 * Export an additional file of an attachment (e.g. a size of an image) to Google Drive.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param int                 $attachment_id The attachment ID.
	 * @param string              $source        The absolute path of the local file.
	 * @param string              $target        The target of the file.
	 * @param array<string,mixed> $credentials   The credentials.
	 *
	 * @return string|bool
	 */
	public function export_size( int $attachment_id, string $source, string $target, array $credentials ): string|bool {
		// bail if the file does not exist.
		if ( ! file_exists( $source ) ) {
			return false;
		}

		// get the mime type of this file.
		$file_type = wp_check_filetype( basename( $source ) );
		$mime_type = is_string( $file_type['type'] ) && '' !== $file_type['type'] ? $file_type['type'] : (string) get_post_mime_type( $attachment_id );

		// get the user, whose connection is used: the owner of the external source.
		$user = $this->get_owner( $attachment_id, $credentials );

		// upload the file.
		$file_id = $this->upload( $source, $mime_type, $target, $credentials, $user );

		// bail if it could not be uploaded.
		if ( false === $file_id ) {
			return false;
		}

		// share the file for anyone with the link, if it should be public, otherwise remove it again.
		if ( empty( $credentials['private'] ) && ! $this->share_publicly( $file_id, $target, $user ) ) {
			$this->remove_uploaded_file( $file_id, $target, $user );
			return false;
		}

		// get the main object.
		$google_drive_object = GoogleDrive::get_instance();

		// return the internal URL for private files.
		if ( ! empty( $credentials['private'] ) ) {
			return $google_drive_object->get_url_mark() . $file_id;
		}

		// return the public URL.
		return $google_drive_object->get_public_url_for_file_id( $file_id );
	}

	/**
	 * Delete an additional file of an attachment in Google Drive.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param int                 $attachment_id The attachment ID.
	 * @param string              $url           The URL of the file.
	 * @param string              $target        The target of the file.
	 * @param array<string,mixed> $credentials   The credentials.
	 *
	 * @return bool
	 */
	public function delete_size( int $attachment_id, string $url, string $target, array $credentials ): bool {
		// get the main object.
		$google_drive_object = GoogleDrive::get_instance();

		// get the file ID from the URL.
		$file_id = '';
		if ( str_starts_with( $url, $google_drive_object->get_url_mark() ) ) {
			$file_id = substr( $url, strlen( $google_drive_object->get_url_mark() ) );
		} else {
			$query = array();
			wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$file_id = isset( $query['id'] ) && is_string( $query['id'] ) ? $query['id'] : '';
		}

		// bail if no file ID could be detected.
		if ( '' === $file_id ) {
			return false;
		}

		// set the fields.
		$google_drive_object->set_fields( isset( $credentials['fields'] ) ? $credentials['fields'] : array() );

		// get the client with the connection of the owner of the external source.
		$client = $google_drive_object->get_client_for_user( $this->get_owner( $attachment_id, $credentials ) );

		// bail if client is not a Client object.
		if ( ! $client instanceof \ExternalFilesFromGoogleDrive\Dependencies\Google\Client ) {
			return false;
		}

		// delete the file.
		try {
			( new Drive( $client ) )->files->delete( $file_id );
		} catch ( Exception $e ) {
			// log this event.
			Log::get_instance()->create( __( 'File could not be delete from Google Drive. Error:', 'external-files-from-google-drive' ) . ' <code>' . esc_html( $e->getMessage() ) . '</code>', $url, 'error' );

			// do nothing more.
			return false;
		}

		// return true as the file has been deleted.
		return true;
	}

	/**
	 * Upload the given local file to the given target in Google Drive and return the ID of the file, or false.
	 *
	 * @param string              $file_path   The absolute path of the local file.
	 * @param string              $mime_type   The mime type of the file.
	 * @param string              $target      The target.
	 * @param array<string,mixed> $credentials The credentials.
	 * @param WP_User|false       $user        The user, whose connection is used (false for the actual user or the website).
	 *
	 * @return string|false
	 */
	private function upload( string $file_path, string $mime_type, string $target, array $credentials, WP_User|false $user = false ): string|false {
		// get the main object.
		$google_drive_object = GoogleDrive::get_instance();

		// set the fields on it.
		$google_drive_object->set_fields( isset( $credentials['fields'] ) ? $credentials['fields'] : array() );

		// get the client.
		$client = $google_drive_object->get_client_for_user( $user );

		// bail if client is not a Client object.
		if ( ! $client instanceof \ExternalFilesFromGoogleDrive\Dependencies\Google\Client ) {
			return false;
		}

		// connect to Google Drive.
		$service = new Drive( $client );

		// set the query for the file metadata.
		$query = array(
			'name' => basename( $file_path ),
		);

		// add the directory, if set and if it is not the root of Google Drive.
		if ( ! empty( $credentials['directory'] ) && $google_drive_object->get_default_directory() !== $credentials['directory'] ) {
			$query['parents'] = array( str_replace( '/', '', $credentials['directory'] ) );
		}

		// get the folders of the target below the directory (e.g., for the folder structure of exports).
		$folders = $this->get_folders_from_target( $target, $credentials );

		// get or create the folders and use the last one as parent of the file.
		if ( ! empty( $folders ) ) {
			try {
				$query['parents'] = array( $this->get_folder_id( $service, isset( $query['parents'] ) ? $query['parents'][0] : 'root', $folders ) );
			} catch ( Exception $e ) {
				// log this event.
				Log::get_instance()->create( __( 'Folder for the file could not be created in Google Drive. Error:', 'external-files-from-google-drive' ) . ' <code>' . esc_html( $e->getMessage() ) . '</code>', $target, 'error' );

				// do nothing more.
				return false;
			}
		}

		// set defer for the client to accept big files.
		$client->setDefer( true );

		// set the file metadata.
		$file_meta_data = new DriveFile( $query );

		// create the file per request.
		try {
			$request = $service->files->create( $file_meta_data, array( 'fields' => 'id' ) );

			// set chunk size for upload.
			$chunk_size = $this->get_chunk_size();
			$media      = new MediaFileUpload(
				$client,
				$request,
				$mime_type,
				'',
				true,
				$chunk_size
			);

			// set the file size.
			$media->setFileSize( absint( filesize( $file_path ) ) );

			/**
			 * Transfer the file per chunk.
			 *
			 * Hint: This is not compatible with WCS, but we need to read chunks here, which is not possible with WP_Filesystem (at present).
			 */
			$result = null;
			$handle = fopen( $file_path, 'rb' );
			if ( ! $handle ) {
				return false;
			}
			while ( ! feof( $handle ) ) {
				$chunk  = fread( $handle, $chunk_size );
				$result = $media->nextChunk( $chunk );
			}
			fclose( $handle );

			// disable defer for the client.
			$client->setDefer( false );

			// bail if result code is not 200.
			if ( 200 !== $media->getHttpResultCode() ) {
				// log this event.
				Log::get_instance()->create( __( 'File could not be uploaded to Google Drive. HTTP result code was:', 'external-files-from-google-drive' ) . ' <code>' . $media->getHttpResultCode() . '</code>', $target, 'error' );

				// do nothing more.
				return false;
			}

			// bail if result is not a DriveFile.
			if ( ! $result instanceof DriveFile ) {
				return false;
			}

			// return the ID of the file.
			return (string) $result->id;
		} catch ( Exception $e ) {
			// log this event.
			Log::get_instance()->create( __( 'File could not be uploaded to Google Drive. Error:', 'external-files-from-google-drive' ) . ' <code>' . $e->getMessage() . '</code>', $target, 'error' );

			// return false as we do not get anything.
			return false;
		}
	}

	/**
	 * Delete an exported file.
	 *
	 * @param string              $url           The URL to delete.
	 * @param array<string,mixed> $credentials   The credentials to use.
	 * @param int                 $attachment_id The attachment ID.
	 *
	 * @return bool
	 */
	public function delete_exported_file( string $url, array $credentials, int $attachment_id ): bool {
		// get the main object.
		$google_drive_object = GoogleDrive::get_instance();

		// set the fields on it.
		$google_drive_object->set_fields( isset( $credentials['fields'] ) ? $credentials['fields'] : array() );

		// get the client with the connection of the owner of the external source.
		$client = $google_drive_object->get_client_for_user( $this->get_owner( $attachment_id, $credentials ) );

		// bail if client is not a Client object.
		if ( ! $client instanceof \ExternalFilesFromGoogleDrive\Dependencies\Google\Client ) {
			return false;
		}

		// get the file ID.
		$file_id = get_post_meta( $attachment_id, 'efml_google_drive_file_id', true );

		// bail if file ID is not set.
		if ( empty( $file_id ) ) {
			return false;
		}

		// connect to Google Drive.
		$service = new Drive( $client );

		// delete the file.
		try {
			$service->files->delete( $file_id );

			// return true for success.
			return true;
		} catch ( Exception $e ) {
			// log this event.
			Log::get_instance()->create( __( 'File could not be delete from Google Drive. Error:', 'external-files-from-google-drive' ) . ' <code>' . $e->getMessage() . '</code>', $url, 'error' );

			// return false as we do not get anything.
			return false;
		}
	}

	/**
	 * Return whether this service supports folders for exported files.
	 *
	 * @return bool
	 */
	public function supports_folders(): bool {
		return true;
	}

	/**
	 * Return the folders of the given target below the directory of the external source.
	 *
	 * Returns an empty list if the target is located directly in the directory of the external source
	 * or not located in it at all.
	 *
	 * @param string              $target The target path of the file.
	 * @param array<string,mixed> $credentials The credentials of the external source.
	 *
	 * @return array<int,string>
	 */
	private function get_folders_from_target( string $target, array $credentials ): array {
		// get the directory from the credentials.
		$directory = trailingslashit( isset( $credentials['directory'] ) && is_string( $credentials['directory'] ) ? $credentials['directory'] : '' );

		// bail if the target is not located in the directory.
		if ( ! str_starts_with( $target, $directory ) ) {
			return array();
		}

		// get the folders of the target below the directory.
		$folders = array();
		foreach ( explode( '/', dirname( substr( $target, strlen( $directory ) ) ) ) as $folder ) {
			// bail on relative folders.
			if ( '..' === $folder ) {
				return array();
			}

			// skip empty folders.
			if ( '' === $folder || '.' === $folder ) {
				continue;
			}

			// add the folder.
			$folders[] = $folder;
		}

		// return the list of folders.
		return $folders;
	}

	/**
	 * Return the ID of the last of the given folders below the given parent folder.
	 *
	 * Missing folders are created.
	 *
	 * @param Drive             $service The Google Drive service.
	 * @param string            $parent_id The ID of the parent folder.
	 * @param array<int,string> $folders The list of folder names.
	 *
	 * @return string
	 * @throws Exception Could throw exception.
	 */
	private function get_folder_id( Drive $service, string $parent_id, array $folders ): string {
		foreach ( $folders as $folder ) {
			// search the folder in the parent folder.
			$result = $service->files->listFiles(
				array(
					'q'        => "name = '" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $folder ) . "' and mimeType = 'application/vnd.google-apps.folder' and '" . $parent_id . "' in parents and trashed = false",
					'fields'   => 'files(id)',
					'pageSize' => 1,
				)
			);

			// use the existing folder.
			$files = $result->getFiles();
			if ( ! empty( $files ) ) {
				$parent_id = (string) $files[0]->getId();
				continue;
			}

			// create the folder.
			$created_folder = $service->files->create(
				new DriveFile(
					array(
						'name'     => $folder,
						'mimeType' => 'application/vnd.google-apps.folder',
						'parents'  => array( $parent_id ),
					)
				),
				array( 'fields' => 'id' )
			);
			$parent_id      = (string) $created_folder->getId();
		}

		// return the ID of the last folder.
		return $parent_id;
	}

	/**
	 * Return whether this service could save exported files privately.
	 *
	 * Private files are delivered via the proxy of External Files in Media Library from its cache. This requires
	 * the access token to be saved globally, as the files are loaded without a logged-in user.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @return bool
	 */
	public function supports_private_files(): bool {
		return GoogleDrive::get_instance()->is_access_token_global();
	}

	/**
	 * Return the size of the parts, in which files are uploaded to Google Drive: 8 MB by default.
	 *
	 * Larger parts need less requests, so large files are uploaded faster. Google Drive requires a multiple of 256 KB.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @return int
	 */
	public function get_chunk_size(): int {
		$chunk_size = 8 * MB_IN_BYTES;

		/**
		 * Filter the size of the parts in bytes, in which files are uploaded to Google Drive.
		 *
		 * It is rounded to a multiple of 256 KB, as Google Drive requires it.
		 *
		 * @since 1.4.0 Available since 1.4.0.
		 * @param int $chunk_size The size in bytes.
		 */
		$chunk_size = absint( apply_filters( 'efmlgd_upload_chunk_size', $chunk_size ) );

		// return a multiple of 256 KB, at least 256 KB.
		return max( 1, (int) round( $chunk_size / ( 256 * KB_IN_BYTES ) ) ) * 256 * KB_IN_BYTES;
	}
}
