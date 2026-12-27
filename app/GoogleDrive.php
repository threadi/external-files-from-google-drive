<?php
/**
 * File to handle support for the Google Drive platform.
 *
 * @package external-files-from-google-drive
 */

namespace ExternalFilesFromGoogleDrive;

// prevent direct access.
defined( 'ABSPATH' ) || exit;

use easyDirectoryListingForWordPress\Init;
use easySettingsForWordPress\Fields\Button;
use easySettingsForWordPress\Fields\Checkbox;
use easySettingsForWordPress\Fields\Password;
use easySettingsForWordPress\Fields\Text;
use easySettingsForWordPress\Fields\TextInfo;
use easySettingsForWordPress\Page;
use easySettingsForWordPress\Section;
use easySettingsForWordPress\Tab;
use ExternalFilesFromGoogleDrive\GoogleDrive\Client;
use ExternalFilesFromGoogleDrive\GoogleDrive\Export;
use ExternalFilesInMediaLibrary\ExternalFiles\Export_Base;
use ExternalFilesInMediaLibrary\ExternalFiles\ImportDialog;
use ExternalFilesInMediaLibrary\ExternalFiles\Results;
use ExternalFilesInMediaLibrary\ExternalFiles\Results\Url_Result;
use ExternalFilesInMediaLibrary\Plugin\Admin\Directory_Listing;
use easyDirectoryListingForWordPress\Crypt;
use easyDirectoryListingForWordPress\Taxonomy;
use ExternalFilesInMediaLibrary\Plugin\Helper;
use ExternalFilesInMediaLibrary\Plugin\Log;
use ExternalFilesInMediaLibrary\Plugin\Settings;
use ExternalFilesInMediaLibrary\Services\Service;
use ExternalFilesInMediaLibrary\Services\Service_Base;
use ExternalFilesFromGoogleDrive\Dependencies\Google\Service\Drive;
use ExternalFilesFromGoogleDrive\Dependencies\Google\Service\Drive\DriveFile;
use ExternalFilesFromGoogleDrive\Dependencies\Google\Service\Exception;
use ExternalFilesFromGoogleDrive\Dependencies\Psr\Http\Client\NetworkExceptionInterface;
use ExternalFilesFromGoogleDrive\Dependencies\Psr\Http\Message\ResponseInterface;
use JsonException;
use WP_Error;
use WP_User;

/**
 * Object to handle support for this platform.
 */
class GoogleDrive extends Service_Base implements Service {
	/**
	 * List of the callbacks to encrypt and decrypt settings with their context.
	 *
	 * @var array<string,callable>
	 */
	private array $crypt_callbacks = array();

	/**
	 * The user, whose connection is used for the actual task (e.g. the owner of the external source of a file).
	 *
	 * @var WP_User|false
	 */
	private WP_User|false $context_user = false;

	/**
	 * Return whether the user settings of this service are encrypted with a context.
	 *
	 * The main plugin saves the user settings with the context "usermeta:efml_<name>", if this returns true.
	 *
	 * @return bool
	 */
	public function is_crypt_context_supported(): bool {
		return true;
	}

	/**
	 * Return the callback to encrypt ("save") or decrypt ("read") a setting with its context.
	 *
	 * Values saved without context (by older versions) stay readable. With a main plugin, which does not
	 * support contexts, the callbacks without context are used.
	 *
	 * @param string $type    The type: "save" or "read".
	 * @param string $context The context, e.g. "option:" and the name of the option.
	 *
	 * @return callable
	 */
	protected function get_crypt_callback( string $type, string $context ): callable {
		// return the callback, if it has been created before (the same object is needed for has_filter()).
		$key = $type . ':' . $context;
		if ( isset( $this->crypt_callbacks[ $key ] ) ) {
			return $this->crypt_callbacks[ $key ];
		}

		// get the crypt object.
		$crypt_obj = Crypt::get_instance();

		// create the callback.
		if ( 'save' === $type ) {
			$callback = method_exists( $crypt_obj, 'get_save_callback' ) ? $crypt_obj->get_save_callback( $context ) : array( $this, 'encrypt_value' );
		} else {
			$callback = method_exists( $crypt_obj, 'get_read_callback' ) ? $crypt_obj->get_read_callback( $context ) : array( $this, 'decrypt_value' );
		}

		// remember and return it.
		$this->crypt_callbacks[ $key ] = $callback;
		return $callback;
	}

	/**
	 * The ID of the test file of the connection test.
	 *
	 * @var string
	 */
	private string $connection_test_file_id = '';

	/**
	 * The files of the folder during the connection test.
	 *
	 * @var array<int,DriveFile>|null
	 */
	private ?array $connection_test_files = null;

	/**
	 * The error during reading the folder for the connection test.
	 *
	 * @var \Exception|null
	 */
	private ?\Exception $connection_test_error = null;

	/**
	 * The object name.
	 *
	 * @var string
	 */
	protected string $name = 'google-drive';

	/**
	 * Name of the user meta, which marks the start of a connection by the user (time of the start).
	 */
	private const OAUTH_STARTED_META = 'efml_google_drive_oauth_started';

	/**
	 * Maximum time between the start of a connection and the return from Google (in seconds).
	 */
	private const OAUTH_MAX_DURATION = 30 * MINUTE_IN_SECONDS;

	/**
	 * Marker whether the values of the constants are values of the fields of this service.
	 *
	 * Disabled, as only the API credentials for the direct input could be defined via constants, which are no fields.
	 * Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @var bool
	 */
	protected bool $constants_in_fields = false;

	/**
	 * The public label.
	 *
	 * @var string
	 */
	protected string $label = 'Google Drive';

	/**
	 * Slug of settings tab.
	 *
	 * @var string
	 */
	protected string $settings_sub_tab = 'eml_googledrive';

	/**
	 * The default directory.
	 *
	 * @var string
	 */
	private string $default_directory = 'Google Drive Directory Listing';

	/**
	 * Instance of actual object.
	 *
	 * @var ?GoogleDrive
	 */
	private static ?GoogleDrive $instance = null;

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
	 * @return GoogleDrive
	 */
	public static function get_instance(): GoogleDrive {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Run during activation of the plugin.
	 *
	 * @return void
	 */
	public function activation(): void {}

	/**
	 * Initialize this object.
	 *
	 * @return void
	 */
	public function init(): void {
		// use parent initialization.
		parent::init();

		// add settings.
		add_action( 'init', array( $this, 'init_google_drive' ), 30 );

		// use the protocol in each request, e.g. for private files via the proxy and for exports of uploads by users
		// without the capability for this service. Only if the main plugin checks the capability for imports via the
		// protocol (External Files in Media Library 6.0.0 or newer), otherwise only for users with the capability.
		$protocol_in_each_request = method_exists( '\ExternalFilesInMediaLibrary\ExternalFiles\Protocol_Base', 'is_import_allowed_for_user' ); // @phpstan-ignore function.alreadyNarrowedType
		if ( $protocol_in_each_request ) {
			add_filter( 'efml_protocols', array( $this, 'add_protocol' ) );
		}

		// add the endpoint for the return from Google in each request, as it is also necessary for users without the
		// capability (and visitors), if WordPress creates the rewrite rules. The handling checks the permissions.
		$this->add_oauth_endpoint();
		add_filter( 'query_vars', array( $this, 'set_query_vars' ) );
		add_filter( 'template_include', array( $this, 'check_for_oauth_return_url' ), 10, 1 );

		// bail if user has no capability for this service.
		if ( ! $this->is_import_allowed() ) {
			return;
		}

		// set title.
		$this->title = __( 'Choose file(s) from your Google Drive', 'external-files-from-google-drive' ); // @phpstan-ignore property.notFound

		// use hooks.
		add_action( 'admin_action_eml_google_drive_init', array( $this, 'initiate_connection' ) );
		add_action( 'admin_action_eml_google_drive_disconnect', array( $this, 'disconnect_via_request' ) );
		add_action( 'show_user_profile', array( $this, 'add_user_settings' ) );

		// use the protocol for users with the capability, if the main plugin does not check it for imports.
		if ( ! $protocol_in_each_request ) {
			add_filter( 'efml_protocols', array( $this, 'add_protocol' ) );
		}

		// use our own hooks.
		add_filter( 'efml_prevent_import', array( $this, 'check_url' ), 10, 2 );
		add_filter( 'efmlgd_google_drive_query_params', array( $this, 'set_query_params' ) );
		add_filter( 'efmlgd_google_drive_hide_file', array( $this, 'prevent_not_allowed_files' ), 10, 3 );
		add_filter( 'efml_directory_listing_before_tree_building', array( $this, 'filter_on_directory_request' ), 10, 3 );
		add_filter( 'efml_service_modes', array( $this, 'add_direct_input_mode' ), 10, 2 );
	}

	/**
	 * Add the endpoint for the return from Google (OAuth).
	 *
	 * This must happen in each request, independent of the actual user: WordPress saves only the rules, which are
	 * registered in the request, in which it creates them (e.g. the request of a visitor).
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @return void
	 */
	public function add_oauth_endpoint(): void {
		add_rewrite_rule( $this->get_oauth_slug() . '?$', 'index.php?' . $this->get_oauth_slug() . '=1', 'top' );
	}

	/**
	 * Create the rewrite rules again, if the endpoint for the return from Google is missing in the saved rules.
	 *
	 * Without it the user would get a 404 page after the login at Google.
	 *
	 * @return void
	 */
	private function repair_oauth_endpoint(): void {
		// get the saved rules. WordPress creates them with our endpoint in the next request, if they do not exist.
		$rules = get_option( 'rewrite_rules' );

		// bail if no rules are saved or our endpoint is part of them.
		if ( ! is_array( $rules ) || empty( $rules ) || isset( $rules[ $this->get_oauth_slug() . '?$' ] ) ) {
			return;
		}

		// create them again.
		$this->add_oauth_endpoint();
		flush_rewrite_rules( false );
	}

	/**
	 * Add settings for Google Drive support.
	 *
	 * @return void
	 */
	public function init_google_drive(): void {
		// bail if user has no capability for this service.
		if ( ! Helper::is_cli() && ! current_user_can( 'efml_cap_' . $this->get_name() ) ) {
			return;
		}

		// bail if settings object is missing.
		if ( ! class_exists( '\easySettingsForWordPress\Settings' ) ) {
			return;
		}

		// get the settings object.
		$settings_obj = Settings::get_instance()->get_settings_obj();

		// get the settings page.
		$settings_page = $settings_obj->get_page( \ExternalFilesInMediaLibrary\Plugin\Settings::get_instance()->get_menu_slug() );

		// bail if page does not exist.
		if ( ! $settings_page instanceof Page ) {
			return;
		}

		// get tab for services.
		$services_tab = $settings_page->get_tab( $this->get_settings_tab_slug() );

		// bail if tab does not exist.
		if ( ! $services_tab instanceof Tab ) {
			return;
		}

		// add a new tab for settings.
		$tab = $services_tab->get_tab( $this->get_settings_subtab_slug() );

		// bail if tab does not exist.
		if ( ! $tab instanceof Tab ) {
			return;
		}

		// add a section for file statistics.
		$section = $tab->get_section( 'section_' . $this->get_name() . '_main' );

		// bail if tab does not exist.
		if ( ! $section instanceof Section ) {
			return;
		}

		// add setting for a button to connect.
		if ( defined( 'EFML_ACTIVATION_RUNNING' ) || $this->is_mode( 'global' ) ) {
			$setting = $settings_obj->add_setting( 'eml_google_drive_connector' );
			$setting->set_section( $section );
			$setting->set_autoload( false );
			$setting->prevent_export( true );

			// get the access token of the actual user.
			$access_token = $this->get_access_token();

			// show connect button if no token is set.
			if ( empty( $access_token ) ) {
				// create the dialog.
				$dialog = $this->get_connect_dialog();

				$field = new Button( $settings_obj );
				$field->set_title( __( 'API connection', 'external-files-from-google-drive' ) );
				$field->set_button_title( __( 'Connect now', 'external-files-from-google-drive' ) );
			} else {
				// create the dialog.
				$dialog = $this->get_disconnect_dialog();

				$field = new Button( $settings_obj );
				$field->set_title( __( 'API connection', 'external-files-from-google-drive' ) );
				$field->set_button_title( __( 'Disconnect', 'external-files-from-google-drive' ) );

				// get the creation date from token.
				if ( ! empty( $access_token['created'] ) ) {
					/* translators: %1$s will be replaced by a date and time. */
					$field->set_description( sprintf( __( 'Created at %1$s', 'external-files-from-google-drive' ), Helper::get_format_date_time( gmdate( 'Y-m-d H:i', absint( $access_token['created'] ) ) ) ) . '<br><a href="' . Directory_Listing::get_instance()->get_view_directory_url( $this ) . '" class="button button-secondary">' . __( 'View and import files', 'external-files-from-google-drive' ) . '</a>' );
				}
			}
			$field->add_class( 'easy-dialog-for-wordpress' );
			$field->set_custom_attributes( array( 'data-dialog' => wp_json_encode( $dialog ) ) );
			$setting->set_field( $field );
		}
		if ( defined( 'EFML_ACTIVATION_RUNNING' ) || in_array( $this->get_mode(), array( 'global', 'manually', 'direct_input' ), true ) ) {
			// add setting to show also shared files.
			$setting = $settings_obj->add_setting( 'eml_google_drive_show_shared' );
			$setting->set_section( $section );
			$setting->set_type( 'integer' );
			$setting->set_default( 0 );
			$field = new Checkbox( $settings_obj );
			$field->set_title( __( 'Show shared files', 'external-files-from-google-drive' ) );
			$field->set_setting( $setting );
			$field->set_readonly( $this->is_disabled() );
			$setting->set_field( $field );

			// add setting to show also trashed files.
			$setting = $settings_obj->add_setting( 'eml_google_drive_show_trashed' );
			$setting->set_section( $section );
			$setting->set_type( 'integer' );
			$setting->set_default( 0 );
			$field = new Checkbox( $settings_obj );
			$field->set_title( __( 'Show trashed files', 'external-files-from-google-drive' ) );
			$field->set_setting( $setting );
			$field->set_readonly( $this->is_disabled() );
			$setting->set_field( $field );
		}

		if ( $this->is_mode( 'user' ) ) {
			$setting = $settings_obj->add_setting( 'eml_google_drive_credential_location_hint' );
			$setting->set_section( $section );
			$setting->set_show_in_rest( false );
			$setting->prevent_export( true );
			$field = new TextInfo( $settings_obj );
			$field->set_title( __( 'Hint', 'external-files-from-google-drive' ) );
			/* translators: %1$s will be replaced by a URL. */
			$field->set_description( sprintf( __( 'Each user will find its settings in his own <a href="%1$s">user profile</a>.', 'external-files-from-google-drive' ), $this->get_config_url() ) );
			$setting->set_field( $field );
		}

		if ( $this->is_mode( 'direct_input' ) ) {
			$description = __( 'To fill in Client ID and Client Secret, follow these steps:', 'external-files-from-google-drive' ) . '<ol>';
			/* translators: %1$s and %2$s will be replaced by a URL */
			$description .= '<li>' . sprintf( __( 'Go to this Google Cloud URL: %1$s', 'external-files-from-google-drive' ), '<a href="https://console.cloud.google.com/apis/credentials" target="_blank">https://console.cloud.google.com/apis/credentials</a>' ) . '</li>';
			$description .= '<li>' . __( 'Select the project you want or create a new one.', 'external-files-from-google-drive' ) . '</li>';
			$description .= '<li>' . __( 'Select the project you want or create a new one.', 'external-files-from-google-drive' ) . '</li>';
			$description .= '<li>' . __( 'Under "Library" assign the Google Drive API to the project.', 'external-files-from-google-drive' ) . '</li>';
			$description .= '<li>' . __( 'Create a new set of "OAuth 2.0 Client IDs." There, you will find the Client ID and Client Secret. Copy them.', 'external-files-from-google-drive' ) . '</li>';
			$description .= '<li>' . __( 'Also in this dialog, enter the following as the redirect URL:', 'external-files-from-google-drive' ) . '<code class="copy-text-attr" data-text="' . $this->get_real_redirect_uri() . '" data-copied-label="' . esc_attr__( 'Copied', 'external-files-from-google-drive' ) . '">' . $this->get_real_redirect_uri() . '</code></li>';
			$description .= '<li>' . __( 'Insert the copied Client ID and Client Secret in the fields here and save this form.', 'external-files-from-google-drive' ) . '</li>';
			$description .= '<li>' . __( 'Click on the button below.', 'external-files-from-google-drive' ) . '</li></ol>';
			if ( ! $this->is_direct_input_available() ) {
				$description = '<strong>' . __( 'You need an SSL-certificate for your public domain to use this method. Local domains are not allowed by Google.', 'external-files-from-google-drive' ) . '</strong>';
			}

			// show hint if the value is defined via constant, otherwise the setting.
			if ( $this->show_constant_hint( $section, 'client_id', __( 'Client ID', 'external-files-from-google-drive' ) ) ) {
				// show the redirect URL, which must be set in the OAuth client.
				$setting = $settings_obj->add_setting( 'eml_google_drive_credential_redirect_hint' );
				$setting->set_section( $section );
				$setting->set_show_in_rest( false );
				$setting->prevent_export( true );
				$field = new TextInfo( $settings_obj );
				$field->set_title( __( 'Redirect URL', 'external-files-from-google-drive' ) );
				$field->set_description( ! $this->is_direct_input_available() ? $description : __( 'Enter the following as the redirect URL in the OAuth 2.0 client of your Google Cloud project:', 'external-files-from-google-drive' ) . ' <code class="copy-text-attr" data-text="' . esc_attr( $this->get_real_redirect_uri() ) . '" data-copied-label="' . esc_attr__( 'Copied', 'external-files-from-google-drive' ) . '">' . esc_html( $this->get_real_redirect_uri() ) . '</code>' );
				$setting->set_field( $field );
			} else {
				// add setting for the client ID.
				$setting = $settings_obj->add_setting( 'eml_google_drive_credential_client_id' );
				$setting->set_section( $section );
				$setting->set_show_in_rest( false );
				$setting->prevent_export( true );
				$setting->set_read_callback( $this->get_crypt_callback( 'read', 'option:eml_google_drive_credential_client_id' ) );
				$setting->set_save_callback( $this->get_crypt_callback( 'save', 'option:eml_google_drive_credential_client_id' ) );
				$field = new Text( $settings_obj );
				$field->set_title( __( 'Client ID', 'external-files-from-google-drive' ) );
				$field->set_description( $description );
				$field->set_placeholder( 'xy-apps.googleusercontent.com' );
				$field->set_readonly( ! $this->is_direct_input_available() );
				$setting->set_field( $field );
			}

			// show hint if the value is defined via constant, otherwise the setting.
			if ( ! $this->show_constant_hint( $section, 'client_secret', __( 'Client Secret', 'external-files-from-google-drive' ) ) ) {
				// add setting for the client secret.
				$setting = $settings_obj->add_setting( 'eml_google_drive_credential_client_secret' );
				$setting->set_section( $section );
				$setting->set_show_in_rest( false );
				$setting->prevent_export( true );
				$setting->set_read_callback( $this->get_crypt_callback( 'read', 'option:eml_google_drive_credential_client_secret' ) );
				$setting->set_save_callback( $this->get_crypt_callback( 'save', 'option:eml_google_drive_credential_client_secret' ) );
				$field = new Password( $settings_obj );
				$field->set_title( __( 'Client Secret', 'external-files-from-google-drive' ) );
				$field->set_placeholder( 'AbCdEfG' );
				$field->set_readonly( ! $this->is_direct_input_available() );
				$setting->set_field( $field );
			}

			// Connect/Disconnect-Button, wie in den anderen Modi.
			$setting = $settings_obj->add_setting( 'eml_google_drive_connector' );
			$setting->set_section( $section );
			$setting->set_autoload( false );
			$setting->prevent_export( true );

			$access_token         = $this->get_access_token();
			$custom_client_id     = $this->get_credential( 'eml_google_drive_credential_client_id' );
			$custom_client_secret = $this->get_credential( 'eml_google_drive_credential_client_secret' );

			$field = new Button( $settings_obj );
			$field->set_title( __( 'API connection', 'external-files-from-google-drive' ) );
			if ( empty( $access_token ) ) {
				$field->set_button_title( __( 'Connect now', 'external-files-from-google-drive' ) );

				if ( empty( $custom_client_id ) || empty( $custom_client_secret ) || ! $this->is_direct_input_available() ) {
					$field->set_readonly( true );
					$field->set_description( __( 'Please save your Client ID and Client Secret first.', 'external-files-from-google-drive' ) );
				} else {
					$field->add_class( 'easy-dialog-for-wordpress' );
					$field->set_custom_attributes( array( 'data-dialog' => Helper::get_json( $this->get_connect_dialog() ) ) );
				}
			} else {
				$field->set_button_title( __( 'Disconnect', 'external-files-from-google-drive' ) );
				$field->add_class( 'easy-dialog-for-wordpress' );
				$field->set_custom_attributes( array( 'data-dialog' => Helper::get_json( $this->get_disconnect_dialog() ) ) );
			}
			$setting->set_field( $field );
		}

		// add invisible setting for global access token.
		$setting = $settings_obj->add_setting( 'eml_google_drive_access_tokens' );
		$setting->set_section( $section );
		$setting->set_type( 'array' );
		$setting->set_default( array() );
		$setting->prevent_export( true );
		$setting->set_show_in_rest( array( 'schema' => array( 'items' => array( 'type' => 'string' ) ) ) );
		$setting->set_save_callback( array( $this, 'preserve_tokens_value' ) );
	}

	/**
	 * Add our own protocol.
	 *
	 * @param array<string> $protocols List of protocols.
	 *
	 * @return array<string>
	 */
	public function add_protocol( array $protocols ): array {
		// only add the protocol if access_token for actual user is set.
		if ( empty( $this->get_access_token() ) ) {
			return $protocols;
		}

		// add the Google Drive protocol before the HTTPS-protocol and return resulting list of protocols.
		array_unshift( $protocols, 'ExternalFilesFromGoogleDrive\GoogleDrive\Protocol' );

		// return the resulting list.
		return $protocols;
	}

	/**
	 * Set a pseudo-directory to force the directory listing.
	 *
	 * @return string
	 */
	public function get_directory(): string {
		// bail if directory is set on the object.
		if ( ! empty( $this->directory ) ) {
			return $this->directory;
		}

		// return the main directory name.
		return $this->default_directory;
	}

	/**
	 * Return the name of the main directory, which is used for the root of Google Drive.
	 *
	 * @return string
	 */
	public function get_default_directory(): string {
		return $this->default_directory;
	}

	/**
	 * Return whether the access token is saved globally (and not per user).
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @return bool
	 */
	public function is_access_token_global(): bool {
		return $this->is_mode( 'global' ) || $this->is_mode( 'direct_input' );
	}

	/**
	 * Return access token depending on the actual mode.
	 *
	 * @return array<string,mixed>
	 */
	public function get_access_token(): array {
		// get it global, if this is enabled.
		if ( $this->is_mode( 'global' ) || $this->is_mode( 'direct_input' ) ) {
			return get_option( 'eml_google_drive_access_tokens', array() );
		}

		// save it user-specific, if this is enabled.
		if ( in_array( $this->get_mode(), array( 'user', 'manually' ), true ) ) {
			// get the user set on the object.
			$user = $this->get_user();

			// bail if user is not available.
			if ( ! $user instanceof WP_User ) {
				return array();
			}

			// get the value.
			$access_token_json = Crypt::get_instance()->decrypt( (string) get_user_meta( $user->ID, 'efml_google_drive_access_tokens', true ), 'usermeta:efml_google_drive_access_tokens' );

			// bail if string is empty.
			if ( empty( $access_token_json ) ) {
				return array();
			}

			// convert JSON to array.
			$access_token = json_decode( $access_token_json, true );

			// bail if token is not an array.
			if ( ! is_array( $access_token ) ) {
				return array();
			}

			// return the access token.
			return $access_token;
		}

		// return nothing.
		return array();
	}

	/**
	 * Return the user for the connection to Google Drive: the user set for the actual task (e.g. the owner of the
	 * external source of a file), otherwise the configured or the actual user.
	 *
	 * @return WP_User|false
	 */
	protected function get_user(): WP_User|false {
		// use the user of the actual task, if set.
		if ( $this->context_user instanceof WP_User ) {
			return $this->context_user;
		}

		// use the configured or the actual user.
		return parent::get_user();
	}

	/**
	 * Return the user, whose connection to Google Drive is used for the given external source: its owner.
	 *
	 * Only if each user has its own connection to Google Drive. Returns false, if the connection of the website is
	 * used or the owner is unknown.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param int $term_id The ID of the external source.
	 *
	 * @return WP_User|false
	 */
	public function get_owner_of_source( int $term_id ): WP_User|false {
		// bail if the connection of the website is used.
		if ( 0 === $term_id || $this->is_access_token_global() ) {
			return false;
		}

		// bail if this is not an external source of Google Drive.
		if ( $this->get_name() !== get_term_meta( $term_id, 'type', true ) ) {
			return false;
		}

		// get the owner of the external source.
		$user = get_user_by( 'id', absint( get_term_meta( $term_id, 'user_id', true ) ) );

		// return the user, if it exists.
		return $user instanceof WP_User ? $user : false;
	}

	/**
	 * Return the user, whose connection to Google Drive is used for the given file: the owner of its external source.
	 *
	 * So the file could be exported and deleted with the connection it belongs to, independent of the actual user
	 * (e.g. in the background via cron or for uploads of other users). Returns false, if the connection of the
	 * website is used or the external source is unknown.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param int $attachment_id The attachment ID of the file.
	 *
	 * @return WP_User|false
	 */
	public function get_owner_of_file( int $attachment_id ): WP_User|false {
		// bail if the connection of the website is used.
		if ( 0 === $attachment_id || $this->is_access_token_global() ) {
			return false;
		}

		// get the external sources of this file: the export sources and the assigned external sources.
		$term_ids = get_post_meta( $attachment_id, 'efml_export_sources', true );
		if ( ! is_array( $term_ids ) ) {
			$term_ids = array();
		}
		$assigned = wp_get_object_terms( $attachment_id, Taxonomy::get_instance()->get_name(), array( 'fields' => 'ids' ) );
		if ( is_array( $assigned ) ) {
			$term_ids = array_merge( $term_ids, $assigned );
		}

		// use the owner of the first external source of Google Drive.
		foreach ( array_unique( array_map( 'absint', $term_ids ) ) as $term_id ) {
			$user = $this->get_owner_of_source( $term_id );
			if ( $user instanceof WP_User ) {
				return $user;
			}
		}

		// return false as no owner is known.
		return false;
	}

	/**
	 * Return the Google client with the connection of the given user (without user: of the actual user or of the
	 * website). A refreshed token is saved for this user.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param WP_User|false $user The user.
	 *
	 * @return \ExternalFilesFromGoogleDrive\Dependencies\Google\Client|false
	 */
	public function get_client_for_user( WP_User|false $user ): \ExternalFilesFromGoogleDrive\Dependencies\Google\Client|false {
		$previous           = $this->context_user;
		$this->context_user = $user;
		try {
			return ( new Client( $this->get_access_token() ) )->get_client( $user instanceof WP_User ? $user->ID : 0 );
		} finally {
			$this->context_user = $previous;
		}
	}

	/**
	 * Set the access token for the actual WordPress user.
	 *
	 * @param array<string,string> $access_token The access token.
	 * @param int                  $user_id The user ID (optional).
	 *
	 * @return void
	 */
	public function set_access_token( array $access_token, int $user_id = 0 ): void {
		// save it global, if this is enabled.
		if ( $this->is_mode( 'global' ) ) {
			// log event.
			Log::get_instance()->create( __( 'New Google Drive access token saved for global usage.', 'external-files-from-google-drive' ), '', 'info', 2 );

			// save the updated token.
			update_option( 'eml_google_drive_access_tokens', $access_token );
		}

		// save it global, if this is enabled.
		if ( $this->is_mode( 'direct_input' ) ) {
			// log event.
			Log::get_instance()->create( __( 'New Google Drive access token saved for direct input usage.', 'external-files-from-google-drive' ), '', 'info', 2 );

			// save the updated token.
			update_option( 'eml_google_drive_access_tokens', $access_token );
		}

		// save it user-specific, if this is enabled.
		if ( in_array( $this->get_mode(), array( 'user', 'manually' ), true ) ) {
			// get the user_id from the session if it is not set.
			if ( 0 === $user_id ) {
				// get the user.
				$user = $this->get_user();
				if ( ! $user instanceof WP_User ) { // @phpstan-ignore instanceof.alwaysTrue
					return;
				}
				$user_id = $user->ID;
			} else {
				// get the user object.
				$user = get_user_by( 'id', $user_id );
				if ( ! $user instanceof WP_User ) {  // @phpstan-ignore instanceof.alwaysTrue
					return;
				}
			}

			// log event.
			/* translators: %1$s will be replaced by the username. */
			Log::get_instance()->create( sprintf( __( 'New Google Drive access token saved for user %1$s.', 'external-files-from-google-drive' ), '<em>' . $user->display_name . '</em>' ), '', 'info', 2 );

			// save the token.
			update_user_meta( $user_id, 'efml_google_drive_access_tokens', Crypt::get_instance()->encrypt( Helper::get_json( $access_token ), 'usermeta:efml_google_drive_access_tokens' ) );
		}
	}

	/**
	 * Delete the access token for the actual WordPress user.
	 *
	 * @return bool
	 */
	public function delete_access_token(): bool {
		// delete it global, if this is enabled.
		if ( $this->is_mode( 'global' ) || $this->is_mode( 'direct_input' ) ) {
			// clear the global list.
			update_option( 'eml_google_drive_access_tokens', array() );
		}

		// delete it user-specific, if this or manually mode is enabled.
		if ( in_array( $this->get_mode(), array( 'user', 'manually' ), true ) ) {
			// get the user.
			$user = $this->get_user();
			if ( ! $user instanceof WP_User ) { // @phpstan-ignore instanceof.alwaysTrue
				return false;
			}
			$user_id = $user->ID;

			// clear the user meta.
			delete_user_meta( $user_id, 'efml_google_drive_access_tokens' );
		}

		// return true as token has been removed.
		return true;
	}

	/**
	 * Add our OAuth slug to the allowed vars.
	 *
	 * @param array<int,string> $query_vars List of vars.
	 *
	 * @return array<int,string>
	 */
	public function set_query_vars( array $query_vars ): array {
		$query_vars[] = $this->get_oauth_slug();
		return $query_vars;
	}

	/**
	 * Check if given URL is using a not possible Google Drive-URL.
	 *
	 * @param bool   $results The result.
	 * @param string $url The used URL.
	 *
	 * @return bool
	 */
	public function check_url( bool $results, string $url ): bool {
		// bail if this is not a Google-URL.
		if ( ! str_contains( $url, 'google.com' ) ) {
			return $results;
		}

		// list of "Google Drive"-URLs, which cannot be used for <img>-elements.
		$blacklist = array(
			'https://drive.google.com/file/',
		);

		// check the URL against the blacklist.
		$match = false;
		foreach ( $blacklist as $blacklist_url ) {
			if ( str_contains( $url, $blacklist_url ) ) {
				$match = true;
			}
		}

		// bail on no match => GoogleDrive URL could be used.
		if ( ! $match ) {
			return false;
		}

		// log this event.
		Log::get_instance()->create( __( 'Given GoogleDrive-URL could not be used as external file in websites.', 'external-files-from-google-drive' ), esc_url( $url ), 'error' );

		// return result to prevent any further import.
		return true;
	}

	/**
	 * Return the Google OAuth Client ID.
	 *
	 * @return string
	 */
	public function get_client_id(): string {
		// set our client ID.
		$client_id = EFML_GOOGLE_OAUTH_CLIENT_ID;

		// use custom client ID if direct input is used.
		if ( $this->is_mode( 'direct_input' ) ) {
			$custom = $this->get_credential( 'eml_google_drive_credential_client_id' );
			if ( ! empty( $custom ) ) {
				$client_id = $custom;
			}
		}

		// show deprecated warning for the old hook name.
		$client_id = apply_filters_deprecated( 'eml_google_drive_client_id', array( $client_id ), '5.0.0', 'efml_google_drive_client_id' );

		/**
		 * Filter the Google OAuth Client ID for the app used to connect Google Drive.
		 *
		 * @since 3.0.0 Available since 3.0.0.
		 * @param string $client_id The client ID.
		 */
		return apply_filters( 'efmlgd_google_drive_client_id', $client_id );
	}

	/**
	 * Return the client secret set in direct input mode.
	 *
	 * @return string
	 */
	public function get_client_secret(): string {
		if ( $this->is_mode( 'direct_input' ) ) {
			return $this->get_credential( 'eml_google_drive_credential_client_secret' );
		}
		return '';
	}

	/**
	 * Return the decrypted value of a credential setting for the direct input mode.
	 *
	 * The values are saved encrypted. If the setting is registered (only for users with the capability for this
	 * service), the settings object decrypts it already during reading. Otherwise, we must decrypt it here.
	 *
	 * @param string $option_name The name of the option.
	 *
	 * @return string
	 */
	private function get_credential( string $option_name ): string {
		// use the value of the constant, if set.
		$constant_value = $this->get_constant_value_if_supported( str_replace( 'eml_google_drive_credential_', '', $option_name ) );
		if ( ! is_null( $constant_value ) ) {
			return $constant_value;
		}

		// get the value.
		$value = get_option( $option_name );

		// bail if value is not a string.
		if ( ! is_string( $value ) ) {
			return '';
		}

		// bail if the value is already decrypted during reading.
		if ( false !== has_filter( 'option_' . $option_name, $this->get_crypt_callback( 'read', 'option:' . $option_name ) ) ) {
			return $value;
		}

		// return the decrypted value.
		return call_user_func( $this->get_crypt_callback( 'read', 'option:' . $option_name ), $value );
	}

	/**
	 * Return the real return URL where the user will land after successfully connection via OAuth.
	 *
	 * @return string
	 */
	private function get_real_redirect_uri(): string {
		// set the token.
		$real_redirect_uri = get_option( 'siteurl' ) . '/' . $this->get_oauth_slug() . '/';

		// use a parameter, if no permalink structure is set: the endpoint does not exist then.
		if ( empty( get_option( 'permalink_structure', '' ) ) ) {
			$real_redirect_uri = trailingslashit( get_home_url() ) . '?' . $this->get_oauth_slug() . '=1';
		}

		// show deprecated warning for the old hook name.
		$real_redirect_uri = apply_filters_deprecated( 'eml_google_drive_real_redirect_uri', array( $real_redirect_uri ), '5.0.0', 'efml_google_drive_real_redirect_uri' );

		/**
		 * Filter the real redirect URI to connect the Google OAuth Client.
		 *
		 * @since 3.0.0 Available since 3.0.0.
		 * @param string $real_redirect_uri The real redirect URI.
		 */
		return apply_filters( 'efmlgd_google_drive_real_redirect_uri', $real_redirect_uri );
	}

	/**
	 * Return the state used for the connection to Google OAuth.
	 *
	 * The string is made up of:
	 * - The plugin slug.
	 * - The base64 encoded string with the installation hash.
	 * - The base64 encoded return URL.
	 *
	 * @return string
	 */
	private function get_state(): string {
		// get the crypt method.
		$crypt_method = Crypt::get_instance()->get_method();

		// bail if crypt method could not be read.
		if ( ! $crypt_method ) {
			return '';
		}

		// set the state.
		$state = Helper::get_plugin_slug() . ':' . base64_encode( $crypt_method->get_hash() ) . ':' . base64_encode( $this->get_real_redirect_uri() );

		// show deprecated warning for the old hook name.
		$state = apply_filters_deprecated( 'eml_google_drive_state', array( $state ), '5.0.0', 'efml_google_drive_state' );

		/**
		 * Filter the token to connect the Google OAuth Client.
		 *
		 * @since 3.0.0 Available since 3.0.0.
		 * @param string $state The token.
		 */
		return apply_filters( 'efmlgd_google_drive_state', $state );
	}

	/**
	 * Return the redirect URI used for the connection to Google OAuth by our app.
	 *
	 * The URL must be explicitly released in the API settings for the above client ID in Google.
	 *
	 * @return string
	 */
	private function get_redirect_uri(): string {
		// set the redirect URI.
		$redirect_uri = EFML_GOOGLE_OAUTH_SERVICE_URL;

		// get the real redirect URL if direct input is used.
		if ( $this->is_mode( 'direct_input' ) ) {
			$redirect_uri = $this->get_real_redirect_uri();
		}

		// show deprecated warning for the old hook name.
		$redirect_uri = apply_filters_deprecated( 'eml_google_drive_redirect_uri', array( $redirect_uri ), '5.0.0', 'efml_google_drive_redirect_uri' );

		/**
		 * Filter the redirect URI to connect the Google OAuth Client.
		 *
		 * @since 3.0.0 Available since 3.0.0.
		 * @param string $redirect_uri The redirect URI.
		 */
		return apply_filters( 'efmlgd_google_drive_redirect_uri', $redirect_uri );
	}

	/**
	 * Initiate the Google Drive connection.
	 *
	 * @return void
	 */
	public function initiate_connection(): void {
		// check nonce.
		check_admin_referer( 'eml-google-drive-initiate', 'nonce' );

		// bail if the actual user is not allowed to change the connection.
		if ( ! $this->is_connection_change_allowed() ) {
			wp_die( esc_html__( 'You are not allowed to connect Google Drive.', 'external-files-from-google-drive' ) );
		}

		// remember the start of the connection by this user: only then the response of Google is accepted.
		update_user_meta( get_current_user_id(), self::OAUTH_STARTED_META, time() );

		// make sure that the return URL is available.
		$this->repair_oauth_endpoint();

		// set params for OAuth2-Request to get access to Google Drive.
		$params = array(
			'response_type'           => 'code',
			'client_id'               => $this->get_client_id(), // the client ID used by our Google App.
			'redirect_uri'            => $this->get_redirect_uri(), // the return URL for the Google App.
			'scope'                   => 'https://www.googleapis.com/auth/drive',
			'state'                   => $this->get_state(), // configuration for our return URL for the Google App.
			'access_type'             => 'offline', // allows usage in PHP-apps.
			'include_granted_scopes'  => 'false',
			'enable_granular_consent' => 'true', // forces usage of explicit configured field to use for each query.
			'prompt'                  => 'select_account consent', // forces consent dialog for each user.
		);

		// show deprecated warning for the old hook name.
		$params = apply_filters_deprecated( 'eml_google_drive_connector_params', array( $params ), '5.0.0', 'efml_google_drive_connector_params' );

		/**
		 * Filter the params for Google OAuth request.
		 *
		 * @since 3.0.0 Available since 3.0.0.
		 * @param array $params The list of params.
		 */
		$params = apply_filters( 'efmlgd_google_drive_connector_params', $params );

		// bail if params are empty.
		if ( empty( $params ) ) {
			// redirect user.
			wp_safe_redirect( (string) wp_get_referer() );
			exit;
		}

		// forward the user to initiate the connection via OAuth.
		header( 'Location: https://accounts.google.com/o/oauth2/auth?' . http_build_query( $params, '', '&' ) );
	}

	/**
	 * Disconnect the API connection.
	 *
	 * @return void
	 * @noinspection PhpNoReturnAttributeCanBeAddedInspection
	 */
	public function disconnect_via_request(): void {
		// check nonce.
		check_admin_referer( 'eml-google-drive-disconnect', 'nonce' );

		// bail if the actual user is not allowed to change the connection.
		if ( ! $this->is_connection_change_allowed() ) {
			wp_die( esc_html__( 'You are not allowed to disconnect Google Drive.', 'external-files-from-google-drive' ) );
		}

		// delete the token.
		$this->delete_access_token();

		// redirect user.
		wp_safe_redirect( (string) wp_get_referer() );
		exit;
	}

	/**
	 * Return the OAuth slug for the real return URL.
	 *
	 * @return string
	 */
	private function get_oauth_slug(): string {
		$slug = 'emlgoogledrive';

		/**
		 * Filter the OAuth slug for the real return URL.
		 *
		 * @since 1.1.0 Available since 1.1.0.
		 * @param string $slug The slug.
		 */
		return apply_filters( 'efmlgd_google_drive_slug', $slug );
	}

	/**
	 * Return whether the actual user is allowed to connect or disconnect Google Drive in the actual mode.
	 *
	 * The connection for the whole website could only be changed by users, who are allowed to manage the settings.
	 *
	 * @return bool
	 */
	private function is_connection_change_allowed(): bool {
		// bail if the user is not allowed to use this service.
		if ( ! is_user_logged_in() || ! current_user_can( EFML_CAP_NAME ) || ! current_user_can( 'efml_cap_' . $this->get_name() ) ) {
			return false;
		}

		// the connection for the whole website.
		if ( $this->is_mode( 'global' ) || $this->is_mode( 'direct_input' ) ) {
			return current_user_can( 'manage_options' );
		}

		// return true as the user changes their own connection.
		return true;
	}

	/**
	 * Return whether the actual user has started a connection to Google Drive in the last 30 minutes.
	 *
	 * @return bool
	 */
	private function is_connection_started_by_user(): bool {
		// get the time of the start.
		$started = absint( get_user_meta( get_current_user_id(), self::OAUTH_STARTED_META, true ) );

		// return whether it has been started in time.
		return $started > 0 && ( time() - $started ) <= self::OAUTH_MAX_DURATION;
	}

	/**
	 * Check for requested OAuth return URL.
	 *
	 * @param string $template The requested template.
	 *
	 * @return string
	 * @throws JsonException Could throw exception.
	 */
	public function check_for_oauth_return_url( string $template ): string {
		// bail if the slug is unused.
		if ( empty( get_query_var( $this->get_oauth_slug() ) ) ) {
			return $template;
		}

		// bail if this is a visitor: nothing to log, as everyone could request this URL.
		if ( ! is_user_logged_in() ) {
			return Helper::get_404_template();
		}

		// bail if the response does not belong to a connection, which the actual user has started and is allowed to.
		if ( ! $this->is_connection_change_allowed() || ! $this->is_connection_started_by_user() ) {
			Log::get_instance()->create( __( 'The response from Google OAuth does not match a connection started by this user and has been ignored.', 'external-files-from-google-drive' ), '', 'error' );
			return Helper::get_404_template();
		}

		// the start of the connection must only be usable once.
		delete_user_meta( get_current_user_id(), self::OAUTH_STARTED_META );

		// if direct input is used, get the codes from the request.
		if ( $this->is_mode( 'direct_input' ) ) {
			// get the state.
			$state = sanitize_text_field( (string) filter_input( INPUT_GET, 'state', FILTER_UNSAFE_RAW ) );

			// bail if state is empty.
			if ( empty( $state ) ) {
				Log::get_instance()->create( __( 'Missing state in Google OAuth response.', 'external-files-from-google-drive' ), '', 'error' );
				return Helper::get_404_template();
			}

			// bail if state is not the expected value.
			if ( $state !== $this->get_state() ) {
				Log::get_instance()->create( __( 'State from Google OAuth response does not match the required value.', 'external-files-from-google-drive' ), '', 'error' );
				return Helper::get_404_template();
			}

			// get the given code.
			$code = filter_input( INPUT_GET, 'code', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

			// bail if no code is given.
			if ( empty( $code ) ) {
				return Helper::get_404_template();
			}

			// initiate the client object.
			$client = new \ExternalFilesFromGoogleDrive\Dependencies\Google\Client();
			$client->setClientId( $this->get_client_id() );
			$client->setClientSecret( $this->get_client_secret() );
			$client->setRedirectUri( $this->get_real_redirect_uri() );

			// get the token.
			$access_token = $client->fetchAccessTokenWithAuthCode( $code );

			// bail on error.
			if ( ! empty( $access_token['error'] ) ) {
				Log::get_instance()->create( __( 'Got error from Google OAuth:', 'external-files-from-google-drive' ) . ' <code>' . wp_json_encode( $access_token ) . '</code>', '', 'error' );
				return Helper::get_404_template();
			}

			// set the token.
			$this->set_access_token( $access_token );

			// redirect to the config URL or back to the quickstart.
			wp_safe_redirect( $this->get_url_after_connection() );
			exit;
		}

		// get access token from request.
		$access_token = filter_input( INPUT_GET, 'access_token', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		// bail if no access token is set.
		if ( empty( $access_token ) ) {
			return Helper::get_404_template();
		}

		// get the decoded access token.
		$access_token_string = base64_decode( $access_token );
		if ( ! $access_token_string ) {
			return Helper::get_404_template();
		}
		$access_token = json_decode( $access_token_string, true, 512, JSON_THROW_ON_ERROR );

		// bail if access token is not an array.
		if ( ! is_array( $access_token ) ) {
			return Helper::get_404_template();
		}

		// bail if return value contains any errors.
		if ( ! empty( $access_token['error'] ) ) {
			// log this event.
			Log::get_instance()->create( __( 'Got error from Google OAuth:', 'external-files-from-google-drive' ) . ' <code>' . wp_json_encode( $access_token ) . '</code>', '', 'error' );

			// return 404-page.
			return Helper::get_404_template();
		}

		// save the token.
		$this->set_access_token( $access_token );

		// forward user to the config URL or back to the quickstart.
		wp_safe_redirect( $this->get_url_after_connection() );
		exit;
	}

	/**
	 * Return all files for the given query, also if Google Drive returns them in multiple parts.
	 *
	 * Google Drive returns at most 1000 files per request (the value of "pageSize"). The following parts are
	 * loaded with the token of the previous part until the list is complete.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param Drive               $service The Google Drive service.
	 * @param array<string,mixed> $query   The query for the list of files.
	 *
	 * @return array<int,DriveFile>
	 * @throws Exception If a request fails.
	 */
	public function get_all_files( Drive $service, array $query ): array {
		// collect the files.
		$files = array();

		// collect the used tokens to prevent endless loops with faulty responses.
		$used_tokens = array();

		do {
			// load the actual part.
			$results = $service->files->listFiles( $query );

			// add its files to the list.
			foreach ( $results->getFiles() as $file_obj ) {
				$files[] = $file_obj;
			}

			// get the token for the next part.
			$token = (string) $results->getNextPageToken();

			// bail if this token has been used already.
			if ( isset( $used_tokens[ $token ] ) ) {
				break;
			}
			$used_tokens[ $token ] = true;

			// use the token for the next part.
			$query['pageToken'] = $token;
		} while ( '' !== $token );

		// return the complete list.
		return $files;
	}

	/**
	 * Enable WP CLI for Google Drive tasks.
	 *
	 * @return void
	 * @noinspection PhpFullyQualifiedNameUsageInspection
	 */
	public function cli(): void {
		\WP_CLI::add_command( 'eml', 'ExternalFilesFromGoogleDrive\GoogleDrive\Cli' );
	}

	/**
	 * Return directory listing from Google Drive.
	 *
	 * @param string $directory The given directory.
	 *
	 * @return array<int|string,mixed>
	 */
	public function get_directory_listing( string $directory ): array {
		// get the client.
		$client_obj = new Client( $this->get_access_token() );
		$client     = $client_obj->get_client();

		// bail if client is not a Client object.
		if ( ! $client instanceof \ExternalFilesFromGoogleDrive\Dependencies\Google\Client ) {
			return array();
		}

		// connect to Google Drive.
		$service = new Drive( $client );

		// collect the request query.
		$query = array(
			'fields'   => 'files(id,name,mimeType,parents,fileExtension,hasThumbnail,iconLink,thumbnailLink,createdTime,modifiedTime,imageMediaMetadata(height,width,rotation,time),size),nextPageToken',
			'pageSize' => 1000,
			'orderBy'  => 'name_natural',
		);

		// show deprecated warning for the old hook name.
		$query = apply_filters_deprecated( 'eml_google_drive_query_params', array( $query, $directory ), '5.0.0', 'efml_google_drive_query_params' );

		/**
		 * Filter the query to get files from Google Drive.
		 *
		 * @since 3.0.0 Available since 3.0.0.
		 * @param array $query The list of params.
		 * @param string $directory The requested directory.
		 */
		$query = apply_filters( 'efmlgd_google_drive_query_params', $query, $directory );

		// get the files (all parts of the list).
		try {
			$files = $this->get_all_files( $service, $query );
		} catch ( Exception $e ) {
			// log event.
			Log::get_instance()->create( __( 'List of files could not be loaded from Google Drive. Error:', 'external-files-from-google-drive' ) . ' <code>' . wp_json_encode( $e->getErrors() ) . '</code>', '', 'error' );

			// create the error entry.
			$error_obj = new Url_Result();
			/* translators: %1$s will be replaced by a URL. */
			$error_obj->set_result_text( sprintf( __( 'List of files could not be loaded from Google Drive. Check the <a href="%1$s" target="_blank">log</a> for detailed information.', 'external-files-from-google-drive' ), Helper::get_log_url() ) );
			$error_obj->set_url( $directory );
			$error_obj->set_error( true );

			// add the error object to the list of errors.
			Results::get_instance()->add( $error_obj );

			// return an empty list as we could not analyse the file.
			return array();
		}

		// bail if list is empty.
		if ( empty( $files ) ) {
			return array();
		}

		// collect the list of files.
		$listing = array(
			'title' => basename( $directory ),
			'files' => array(),
			'dirs'  => array(),
		);

		// show deprecated warning for the old hook name.
		$files = apply_filters_deprecated( 'eml_google_drive_files', array( $files ), '5.0.0', 'efml_google_drive_files' );

		/**
		 * Filter the list of files we got from Google Drive.
		 *
		 * @since 3.0.0 Available since 3.0.0.
		 * @param array<DriveFile> $files List of files.
		 */
		$files = apply_filters( 'efmlgd_google_drive_files', $files );

		// collect list of folders.
		$folders = array();

		// loop through the files and add them to the list.
		foreach ( $files as $file_obj ) {
			$false = false;

			/**
			 * Filter whether given GoogleDrive file should be hidden.
			 *
			 * @since 5.0.0 Available since 5.0.0.
			 *
			 * @param bool $false True if it should be hidden.
			 * @param DriveFile $file_obj The object with the file data.
			 * @param string $directory The requested directory.
			 *
			 * @noinspection PhpConditionAlreadyCheckedInspection
			 */
			if ( apply_filters( 'efmlgd_google_drive_hide_file', $false, $file_obj, $directory ) ) {
				continue;
			}

			// collect the entry.
			$entry = array(
				'title' => $file_obj->getName(),
			);

			// get content-type of this file.
			$mime_type = wp_check_filetype( $file_obj->getName() );

			// bail if file type is not allowed.
			if ( empty( $mime_type['type'] ) ) {
				continue;
			}

			// get thumbnail, if set and enabled.
			$thumbnail = '';
			if ( $file_obj->getHasThumbnail() && Init::get_instance()->is_preview_enabled() ) {
				$thumbnail = '<img src="' . esc_url( $file_obj->getThumbnailLink() ) . '" alt="" class="filepreview">';
			}

			// add settings for entry.
			$entry['file']          = $file_obj->getId();
			$entry['filesize']      = absint( $file_obj->getSize() );
			$entry['mime-type']     = $mime_type['type'];
			$entry['icon']          = '<img src="' . esc_url( (string) $file_obj->getIconLink() ) . '" alt="">';
			$entry['last-modified'] = Helper::get_format_date_time( gmdate( 'Y-m-d H:i:s', absint( strtotime( $file_obj->getCreatedTime() ) ) ) );
			$entry['preview']       = $thumbnail;

			// get directory-data for this file and add the file in the given directories.
			$parent_dirs = $file_obj->getParents();
			if ( $parent_dirs ) {
				// loop through all parent folders, add the directory if it does not exist in the list
				// and add the file to each.
				foreach ( $parent_dirs as $parent_folder_id ) {
					// add the directory if it does not exist atm in the list.
					if ( ! isset( $folders[ trailingslashit( $parent_folder_id ) ] ) ) {
						// get directory data.
						try {
							$parent_folder_obj = $service->files->get( $parent_folder_id );
						} catch ( Exception $e ) {
							// log event.
							Log::get_instance()->create( __( 'Loading folder data results in an error:', 'external-files-from-google-drive' ) . ' <code>' . wp_json_encode( $e->getErrors() ) . '</code>', '', 'error' );

							// do nothing more.
							continue;
						}

						// add the directory to the list.
						$folders[ trailingslashit( $parent_folder_id ) ] = array(
							'title' => $parent_folder_obj->getName(),
							'files' => array(),
							'dirs'  => array(),
						);

						$listing['dirs'][ trailingslashit( $parent_folder_id ) ] = array(
							'title' => $parent_folder_obj->getName(),
							'files' => array(),
							'dirs'  => array(),
						);
					}

					// add the file to this directory.
					$folders[ trailingslashit( $parent_folder_id ) ]['files'][] = $entry;
				}
			} else {
				// simply add the entry to the list if no directory data exist.
				$listing['files'][] = $entry;
			}
		}

		// return the resulting file list.
		return array_merge(
			array(
				$directory => $listing,
			),
			$folders
		);
	}

	/**
	 * Return the actions.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function get_actions(): array {
		// get list of allowed mime types.
		$mimetypes = implode( ',', Helper::get_allowed_mime_types() );

		return array(
			array(
				'action' => 'efml_get_import_dialog( { "service": "' . $this->get_name() . '", "urls": "' . $this->get_url_mark() . '" + file.file, "fields": config.fields, "term": term } );',
				'label'  => __( 'Import', 'external-files-from-google-drive' ),
				'show'   => 'let mimetypes = "' . $mimetypes . '";mimetypes.includes( file["mime-type"] )',
				'hint'   => '<span class="dashicons dashicons-editor-help" title="' . esc_attr__( 'File-type is not supported', 'external-files-from-google-drive' ) . '"></span>',
			),
		);
	}

	/**
	 * Return the URL, to which the user is forwarded after connecting Google Drive.
	 *
	 * This is the quickstart, if the connection has been started there, otherwise the configuration (requires
	 * External Files in Media Library 6.0.0 for the quickstart).
	 *
	 * @return string
	 */
	private function get_url_after_connection(): string {
		// use the URL of the main plugin, which knows the quickstart.
		if ( method_exists( $this, 'get_oauth_return_url' ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return $this->get_oauth_return_url();
		}

		// return the config URL otherwise.
		return $this->get_config_url();
	}

	/**
	 * Return the dialog to connect Google Drive, if it must be connected before it could be used in the quickstart
	 * (requires External Files in Media Library 6.0.0).
	 *
	 * Returns an empty array, if Google Drive is already connected, if the access token is entered manually or if
	 * the actual user is not allowed to connect it.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @return array<string,mixed>
	 */
	public function get_setup_connect_dialog(): array {
		// bail if the access token is entered manually.
		if ( $this->is_mode( 'manually' ) ) {
			return array();
		}

		// bail if Google Drive is already connected.
		if ( ! empty( $this->get_access_token() ) ) {
			return array();
		}

		// bail if the connection for the whole website must not be changed by the actual user.
		if ( $this->is_access_token_global() && ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		// bail if the own OAuth client should be used, but its credentials are missing.
		if ( $this->is_mode( 'direct_input' ) && '' === $this->get_client_secret() ) {
			return array();
		}

		// return the dialog to connect.
		return $this->get_connect_dialog();
	}

	/**
	 * Return the URL of the web interface of Google Drive.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @return string
	 */
	public function get_platform_url(): string {
		return 'https://drive.google.com/drive/my-drive';
	}

	/**
	 * Return global actions.
	 *
	 * @return array<int,array<string,string>>
	 */
	protected function get_global_actions(): array {
		// get the config URL.
		$config_url = $this->get_config_url();

		// create our custom global actions.
		$actions = array(
			array(
				'action' => 'location.href="' . esc_url( $this->get_platform_url() ) . '";',
				'label'  => __( 'Go to Google Drive', 'external-files-from-google-drive' ),
			),
			array(
				'action' => 'location.href="' . esc_url( $config_url ) . '";',
				'label'  => __( 'Settings', 'external-files-from-google-drive' ),
			),
			array(
				'action' => 'efml_get_import_dialog( { "service": "' . $this->get_name() . '", "urls": "' . $this->get_url_mark() . '" + actualDirectoryPath, "fields": config.fields, "term": config.term } );',
				'label'  => __( 'Import active directory', 'external-files-from-google-drive' ),
			),
			array(
				'action' => 'efml_save_as_directory( "' . $this->get_name() . '", actualDirectoryPath, config.fields, config.term );',
				'label'  => __( 'Save active directory as your external source', 'external-files-from-google-drive' ),
			),
		);

		// if config URL is empty, remove this option from the list.
		if ( empty( $config_url ) ) {
			unset( $actions[1] );
		}

		// return the resulting actions.
		return array_merge(
			parent::get_global_actions(),
			$actions
		);
	}

	/**
	 * Return the URL mark, which identifies Google Drive URLs within this plugin.
	 *
	 * @return string
	 */
	public function get_url_mark(): string {
		return 'https://drive.google.com/drive/';
	}

	/**
	 * Return whether this listing object is disabled.
	 *
	 * @return bool
	 */
	public function is_disabled(): bool {
		// not disabled if mode is set 'manually'.
		if ( $this->is_mode( 'manually' ) || $this->is_mode( 'direct_input' ) ) {
			return false;
		}

		// otherwise check the access token.
		return empty( $this->get_access_token() );
	}

	/**
	 * Return the description for this listing object.
	 *
	 * @return string
	 */
	public function get_description(): string {
		// show no description on manual connection mode.
		if ( $this->is_mode( 'manually' ) ) {
			return '';
		}

		// get the config URL.
		$config_url = $this->get_config_url();

		// bail if URL is empty.
		if ( empty( $config_url ) ) {
			return '';
		}

		// return the description with link to settings.
		return '<a class="connect button button-secondary" href="' . esc_url( $config_url ) . '">' . __( 'Connect', 'external-files-from-google-drive' ) . '</a>';
	}

	/**
	 * Set query params depending on plugin settings.
	 *
	 * @param array<string,mixed> $query The list of query params.
	 *
	 * @return array<string,mixed>
	 */
	public function set_query_params( array $query ): array {
		// collect settings for q.
		$q = array();

		// if directory is set, use it.
		if ( ! empty( $this->directory ) && $this->default_directory !== $this->directory ) {
			$q[]                                = "'" . str_replace( '/', '', $this->directory ) . "' in parents";
			$query['includeItemsFromAllDrives'] = true;
			$query['supportsAllDrives']         = true;
		}

		// get it global, if this is enabled.
		if ( in_array( $this->get_mode(), array( 'global', 'manually', 'direct_input' ), true ) ) {
			// do not query for trashed files.
			if ( 1 !== absint( get_option( 'eml_google_drive_show_trashed' ) ) ) {
				$q[] = 'trashed = false';
			}

			// do only query for my own files, not shared files.
			if ( 1 !== absint( get_option( 'eml_google_drive_show_shared' ) ) ) {
				$q[] = "'me' in owners";
			}
		}

		// get the user settings, if this is enabled.
		if ( $this->is_mode( 'user' ) ) {
			// get current user.
			$user = $this->get_user();

			// bail if user is not available.
			if ( ! $user instanceof WP_User ) { // @phpstan-ignore instanceof.alwaysTrue
				return $query;
			}

			// do not query for trashed files.
			if ( 1 !== absint( Crypt::get_instance()->decrypt( (string) get_user_meta( $user->ID, 'efml_google_drive_show_trashed', true ), 'usermeta:efml_google_drive_show_trashed' ) ) ) {
				$q[] = 'trashed = false';
			}

			// do only query for my own files, not shared files.
			if ( 1 !== absint( Crypt::get_instance()->decrypt( (string) get_user_meta( $user->ID, 'efml_google_drive_show_shared', true ), 'usermeta:efml_google_drive_show_shared' ) ) ) {
				$q[] = "'me' in owners";
			}
		}

		// set q.
		$query['q'] = implode( ' and ', $q );

		// return the resulting query param list.
		return $query;
	}

	/**
	 * Preserve the tokens value.
	 *
	 * @param array<string,mixed>|null $new_value The new value.
	 * @param array<string,mixed>      $old_value The old value.
	 *
	 * @return array<string,mixed>
	 */
	public function preserve_tokens_value( array|null $new_value, array $old_value ): array {
		// if new value is null use the old value.
		if ( is_null( $new_value ) ) {
			return $old_value;
		}

		// otherwise return the new value.
		return $new_value;
	}

	/**
	 * Return the URL of our own service to refresh a token.
	 *
	 * @return string
	 */
	private function get_refresh_token_url(): string {
		// set the refresh URI.
		$refresh_uri = EFML_GOOGLE_OAUTH_REFRESH_URL;

		// show deprecated warning for the old hook name.
		$refresh_uri = apply_filters_deprecated( 'eml_google_drive_refresh_uri', array( $refresh_uri ), '5.0.0', 'efml_google_drive_refresh_uri' );

		/**
		 * Filter the redirect URI to connect the Google OAuth Client.
		 *
		 * @since 3.0.0 Available since 3.0.0.
		 * @param string $refresh_uri The redirect URI.
		 */
		return apply_filters( 'efmlgd_google_drive_refresh_uri', $refresh_uri );
	}

	/**
	 * Refresh token by requesting our own endpoint.
	 *
	 * @param \ExternalFilesFromGoogleDrive\Dependencies\Google\Client $client The Google client object.
	 *
	 * @return array<string,mixed>
	 */
	public function get_refreshed_token( \ExternalFilesFromGoogleDrive\Dependencies\Google\Client $client ): array {
		// use another way in direct input mode.
		if ( $this->is_mode( 'direct_input' ) ) {
			$client->setClientId( $this->get_client_id() );
			$client->setClientSecret( $this->get_client_secret() );

			// request the new token.
			$old_refresh_token = $client->getRefreshToken();

			// get the new token.
			$new_token = $client->fetchAccessTokenWithRefreshToken( $old_refresh_token );

			// Google does not deliver a new refresh_token, so wie save the old one here.
			if ( empty( $new_token['refresh_token'] ) && ! empty( $old_refresh_token ) ) {
				$new_token['refresh_token'] = $old_refresh_token;
			}

			// return the token.
			return $new_token;
		}

		// create the URL.
		$url = add_query_arg(
			array(
				'refresh_token' => $client->getRefreshToken(),
			),
			$this->get_refresh_token_url()
		);

		// request the new token.
		$response = wp_safe_remote_get( $url );

		// check the response.
		if ( is_wp_error( $response ) ) {
			// log possible error.
			Log::get_instance()->create( __( 'Error on request to get refreshed token.', 'external-files-from-google-drive' ), '', 'error' );
		} else {
			// get the http status.
			$http_status = $response['http_response']->get_status();

			// bail if http status is not 200.
			if ( 200 !== $http_status ) {
				return array();
			}

			// get the body if the response.
			$body = wp_remote_retrieve_body( $response );

			// bail if body is empty.
			if ( empty( $body ) ) {
				return array();
			}

			// decode the response.
			$access_token = json_decode( $body, true );

			// bail if access token is empty.
			if ( empty( $access_token ) ) {
				return array();
			}

			// return the access token.
			return $access_token;
		}

		// return empty array of no setting is valid.
		return array();
	}

	/**
	 * Check if access token for GoogleDrive is set and valid.
	 *
	 * @param string $directory The directory to check.
	 *
	 * @return bool
	 */
	public function do_login( string $directory ): bool {
		// get the access token.
		$access_token = $this->get_access_token();

		// get config URL.
		$config_url = $this->get_config_url();

		// bail if no access token is set.
		if ( empty( $access_token ) ) {
			// log this event.
			Log::get_instance()->create( __( 'GoogleDrive is not connected!', 'external-files-from-google-drive' ), '', 'error', 1 );

			// create error.
			$error = new WP_Error();
			if ( empty( $config_url ) ) {
				/* translators: %1$s will be replaced with a URL. */
				$error->add( 'efml_service_googledrive', __( 'GoogleDrive is not connected.', 'external-files-from-google-drive' ) );
			} else {
				/* translators: %1$s will be replaced with a URL. */
				$error->add( 'efml_service_googledrive', sprintf( __( 'GoogleDrive is not connected. Please create a connection to Google Drive <a href="%1$s">here</a>.', 'external-files-from-google-drive' ), esc_url( $config_url ) ) );
			}

			// add error.
			$this->add_error( $error );

			// return false as login was not successfully.
			return false;
		}

		// get the client.
		$client_obj = new Client( $access_token );
		try {
			$client = $client_obj->get_client();

			// bail if client is not a Client object.
			if ( ! $client instanceof \ExternalFilesFromGoogleDrive\Dependencies\Google\Client ) {
				// log this event.
				Log::get_instance()->create( __( 'GoogleDrive access token is not valid.', 'external-files-from-google-drive' ), '', 'error', 1 );

				// create error.
				$error = new WP_Error();
				if ( empty( $config_url ) ) {
					$error->add( 'efml_service_googledrive', __( 'GoogleDrive access token appears to be no longer valid.', 'external-files-from-google-drive' ), esc_url( $config_url ) );
				} else {
					/* translators: %1$s will be replaced with a URL. */
					$error->add( 'efml_service_googledrive', sprintf( __( 'GoogleDrive access token appears to be no longer valid. Please create a new connection to Google Drive <a href="%1$s">here</a>.', 'external-files-from-google-drive' ), esc_url( $config_url ) ) );
				}

				// add error.
				$this->add_error( $error );

				// return false as login was not successfully.
				return false;
			}
		} catch ( JsonException $e ) {
			// log this event.
			Log::get_instance()->create( __( 'Error during check of GoogleDrive access token:', 'external-files-from-google-drive' ) . ' <code>' . $e->getMessage() . '</code>', '', 'error', 1 );

			// create error.
			$error = new WP_Error();
			if ( empty( $config_url ) ) {
				$error->add( 'efml_service_googledrive', __( 'GoogleDrive access token appears to be no longer valid.', 'external-files-from-google-drive' ), esc_url( $config_url ) );
			} else {
				/* translators: %1$s will be replaced with a URL. */
				$error->add( 'efml_service_googledrive', sprintf( __( 'GoogleDrive access token appears to be no longer valid. Please create a new connection to Google Drive <a href="%1$s">here</a>.', 'external-files-from-google-drive' ), esc_url( $config_url ) ) );
			}

			// add error.
			$this->add_error( $error );

			// return false as login was not successfully.
			return false;
		}

		// return true as all is ok.
		return true;
	}

	/**
	 * Prevent visibility of not allowed mime types.
	 *
	 * @param bool      $result The result - should be true to prevent the usage.
	 * @param DriveFile $file_obj   The file object.
	 * @param string    $url The used URL.
	 *
	 * @return bool
	 * @noinspection PhpUnusedParameterInspection
	 */
	public function prevent_not_allowed_files( bool $result, DriveFile $file_obj, string $url ): bool {
		// bail if setting is disabled.
		if ( 1 !== absint( get_option( 'eml_directory_listing_hide_not_supported_file_types' ) ) ) {
			return $result;
		}

		// get content type of this file.
		$mime_type = wp_check_filetype( $file_obj->getName() );

		// return whether this file type is allowed (false) or not (true).
		return ! in_array( $mime_type['type'], Helper::get_allowed_mime_types(), true );
	}

	/**
	 * Return only the requested directory.
	 *
	 * @param array<string,mixed> $listing The resulting list.
	 * @param string              $url The called URL.
	 * @param string              $service The used service.
	 *
	 * @return array<string,mixed>
	 */
	public function filter_on_directory_request( array $listing, string $url, string $service ): array {
		// bail if this is not our service.
		if ( $this->get_name() !== $service ) {
			return $listing;
		}

		// bail if this is not a specific directory.
		if ( false !== stripos( $url, $this->get_directory() ) ) {
			return $listing;
		}

		// bail if requested directory is not in list.
		if ( empty( $listing[ $url ] ) ) {
			return array();
		}

		// only return the list of dirs and files for the requested URL.
		return array(
			$url => array(
				'title' => $url,
				'files' => $listing[ $url ]['files'],
				'dirs'  => $listing[ $url ]['dirs'],
			),
		);
	}

	/**
	 * Return the Google Drive specific URL.
	 *
	 * @param string $url The given URL.
	 *
	 * @return string
	 */
	public function get_url( string $url ): string {
		return $this->get_url_mark() . $url;
	}

	/**
	 * Show option to connect to Google Drive on the user profile.
	 *
	 * @param WP_User $user The "WP_User" object for the actual user.
	 *
	 * @return void
	 */
	public function add_user_settings( WP_User $user ): void {
		// bail if settings are not user-specific.
		if ( ! $this->is_mode( 'user' ) ) {
			return;
		}

		// bail if customization for this user is not allowed.
		if ( ! ImportDialog::get_instance()->is_customization_allowed() ) {
			return;
		}

		?><h3 id="efml-<?php echo esc_attr( $this->get_name() ); ?>"><?php echo esc_html__( 'GoogleDrive', 'external-files-from-google-drive' ); ?></h3>
		<div class="efml-user-settings">
			<?php

			// get the actual access token.
			$access_token = $this->get_access_token();

			// if no token is set, show hint.
			if ( empty( $access_token ) ) {
				?>
				<a href="#" class="easy-dialog-for-wordpress button button-secondary" data-dialog="<?php echo esc_attr( Helper::get_json( $this->get_connect_dialog() ) ); ?>"><?php echo esc_html__( 'Connect now', 'external-files-from-google-drive' ); ?></a>
				<?php
			} else {
				?>
				<a href="#" class="easy-dialog-for-wordpress button button-secondary" data-dialog="<?php echo esc_attr( Helper::get_json( $this->get_disconnect_dialog() ) ); ?>"><?php echo esc_html__( 'Disconnect', 'external-files-from-google-drive' ); ?></a><br><br>
				<?php
				// show the creation date of the token, if set.
				if ( ! empty( $access_token['created'] ) ) {
					/* translators: %1$s will be replaced by a date and time. */
					echo wp_kses_post( sprintf( __( 'Created at %1$s', 'external-files-from-google-drive' ), Helper::get_format_date_time( gmdate( 'Y-m-d H:i', absint( $access_token['created'] ) ) ) ) . '<br><br>' );
				}
				echo wp_kses_post( '<a href="' . Directory_Listing::get_instance()->get_view_directory_url( $this ) . '" class="button button-secondary">' . __( 'View and import files', 'external-files-from-google-drive' ) . '</a>' );
			}

			// show settings table.
			$this->get_user_settings_table( absint( $user->ID ) );

			?>
		</div>
		<?php
	}

	/**
	 * Return connect dialog.
	 *
	 * @return array<string,mixed>
	 */
	private function get_connect_dialog(): array {
		// get URL to initiate the connection.
		$url = add_query_arg(
			array(
				'action' => 'eml_google_drive_init',
				'nonce'  => wp_create_nonce( 'eml-google-drive-initiate' ),
			),
			get_admin_url() . 'admin.php'
		);

		return array(
			'className' => 'efml',
			'title'     => __( 'Connect Google Drive', 'external-files-from-google-drive' ),
			'texts'     => array(
				'<p>' . __( 'You will be directed to a Google dialog. Follow this and confirm the approvals.', 'external-files-from-google-drive' ) . '</p>',
				! $this->is_mode( 'direct_input' ) ? '<p>' . __( 'You will also be directed to the website of the plugin developer. This is necessary to allow you to easily share your Google Drive account. No data about you will be stored in this context.', 'external-files-from-google-drive' ) . '</p>' : '',
				'<p><strong>' . __( 'Click on the button below to connect your Google Drive with your website.', 'external-files-from-google-drive' ) . '</strong></p>',
			),
			'buttons'   => array(
				array(
					'action'  => 'location.href="' . $url . '"',
					'variant' => 'primary',
					'text'    => __( 'Connect now', 'external-files-from-google-drive' ),
				),
				array(
					'action'  => 'closeDialog();',
					'variant' => 'secondary',
					'text'    => __( 'Cancel', 'external-files-from-google-drive' ),
				),
			),
		);
	}

	/**
	 * Return disconnect dialog.
	 *
	 * @return array<string,mixed>
	 */
	private function get_disconnect_dialog(): array {
		// get URL to disconnect the connection.
		$url = add_query_arg(
			array(
				'action' => 'eml_google_drive_disconnect',
				'nonce'  => wp_create_nonce( 'eml-google-drive-disconnect' ),
			),
			get_admin_url() . 'admin.php'
		);

		// create the dialog.
		return array(
			'className' => 'efml',
			'title'     => __( 'Disconnect Google Drive', 'external-files-from-google-drive' ),
			'texts'     => array(
				'<p><strong>' . __( 'Click on the button below to disconnect your Google Drive from your website.', 'external-files-from-google-drive' ) . '</strong></p>',
				'<p>' . __( 'Files you downloaded in the media library will still be there and usable.', 'external-files-from-google-drive' ) . '</p>',
			),
			'buttons'   => array(
				array(
					'action'  => 'location.href="' . $url . '"',
					'variant' => 'primary',
					'text'    => __( 'Disconnect now', 'external-files-from-google-drive' ),
				),
				array(
					'action'  => 'closeDialog();',
					'variant' => 'secondary',
					'text'    => __( 'Cancel', 'external-files-from-google-drive' ),
				),
			),
		);
	}

	/**
	 * Return list of user settings.
	 *
	 * @return array<string,mixed>
	 */
	public function get_user_settings(): array {
		$list = array(
			'google_drive_show_shared'  => array(
				'label'    => __( 'Show shared files', 'external-files-from-google-drive' ),
				'field'    => 'checkbox',
				'readonly' => $this->is_disabled(),
			),
			'google_drive_show_trashed' => array(
				'label'    => __( 'Show trashed files', 'external-files-from-google-drive' ),
				'field'    => 'checkbox',
				'readonly' => $this->is_disabled(),
			),
		);

		/**
		 * Filter the list of possible user settings for Google Drive.
		 *
		 * @since 5.0.0 Available since 5.0.0.
		 * @param array<string,mixed> $list The list of settings.
		 */
		return apply_filters( 'efmlgd_service_google_drive_user_settings', $list );
	}

	/**
	 * Check if a file is public.
	 *
	 * @param DriveFile $file         The DriveFile object.
	 * @param Drive     $drive_service_obj The service object used.
	 *
	 * @return bool
	 */
	public function is_file_public( DriveFile $file, Drive $drive_service_obj ): bool {
		try {
			// get the permissions.
			$permissions = $drive_service_obj->permissions->listPermissions( $file->getId() );

			// check each permission.
			foreach ( $permissions->getPermissions() as $permission ) {
				if ( $permission->getType() === 'anyone' && $permission->getRole() === 'reader' ) {
					return true;
				}
			}

			return false;
		} catch ( Exception $e ) {
			Log::get_instance()->create( __( 'Error during loading of file permissions from Google Drive. Error:', 'external-files-from-google-drive' ) . ' <code>' . $e->getMessage() . '</code>', $file->getName(), 'error', 1 );
			return false;
		}
	}

	/**
	 * Return the public URL for a given file ID.
	 *
	 * @param string $file_id The file ID.
	 *
	 * @return string
	 */
	public function get_public_url_for_file_id( string $file_id ): string {
		$url = 'https://drive.usercontent.google.com/download?id=' . $file_id . '&export=download';

		/**
		 * Filter the public URL for a given file ID.
		 *
		 * @since 5.0.0 Available since 5.0.0.
		 * @param string $url The URL.
		 * @param string $file_id The file ID.
		 */
		return apply_filters( 'efmlgd_service_google_drive_public_url', $url, $file_id );
	}

	/**
	 * Return list of fields we need for this listing.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_fields(): array {
		// set fields, if they are empty atm.
		if ( empty( $this->fields ) ) {
			// get the token.
			$token = $this->get_access_token();

			// set the fields.
			$this->fields = array( // @phpstan-ignore property.notFound
				'access_token' => array(
					'name'        => 'access_token',
					'type'        => ( ! empty( $token ) && ! $this->is_mode( 'manually' ) ) || $this->is_mode( 'direct_input' ) ? 'hidden' : 'textarea',
					'label'       => __( 'Access Token', 'external-files-from-google-drive' ),
					'placeholder' => __( 'Enter your access token', 'external-files-from-google-drive' ),
					'value'       => empty( $token ) ? '' : Helper::get_json( $token ),
					'credential'  => true,
				),
				'folder_id'    => array(
					'name'         => 'folder_id',
					'type'         => 'text',
					'label'        => __( 'Folder ID', 'external-files-from-google-drive' ),
					'description'  => __( 'You can find the folder ID in the URL when you show it in your browser.', 'external-files-from-google-drive' ),
					'placeholder'  => __( 'Enter a folder ID', 'external-files-from-google-drive' ),
					'not_required' => true,
				),
			);
		}

		// return the list of fields.
		return parent::get_fields();
	}

	/**
	 * Run during uninstallation of the plugin.
	 *
	 * @return void
	 */
	public function uninstall(): void {
		// TODO delete for all users.
		$this->delete_access_token();

		// remove the markers of started connections of all users.
		delete_metadata( 'user', 0, self::OAUTH_STARTED_META, '', true );
	}

	/**
	 * Return the form title.
	 *
	 * @return string
	 */
	public function get_form_title(): string {
		// get the token.
		$token = $this->get_access_token();

		// show other title if access token is set.
		if ( ! empty( $token ) && ! $this->is_mode( 'manually' ) ) {
			return __( 'Connect to your Google Drive', 'external-files-from-google-drive' );
		}

		// return default hint.
		return __( 'Enter your access token', 'external-files-from-google-drive' );
	}

	/**
	 * Return the form description.
	 *
	 * @return string
	 */
	public function get_form_description(): string {
		// get the token.
		$token = $this->get_access_token();

		// bail if direct mode is used.
		if ( $this->is_mode( 'direct_input' ) ) {
			if ( empty( $token ) ) {
				/* translators: %1$s will be replaced by a URL. */
				return sprintf( __( 'Set your credentials <a href="%1$s">here</a>.', 'external-files-from-google-drive' ), $this->get_config_url() );
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				return __( 'An access token has already been set by an administrator in the plugin settings. Just connect for show the files.', 'external-files-from-google-drive' );
			}
			/* translators: %1$s will be replaced by a URL. */
			return sprintf( __( 'Your credentials are already set <a href="%1$s">here</a>. Just connect for show the files.', 'external-files-from-google-drive' ), $this->get_config_url() );
		}

		// bail if token is set.
		if ( ! empty( $token ) && ! $this->is_mode( 'manually' ) ) {
			// if access token is set in plugin settings.
			if ( $this->is_mode( 'global' ) ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return __( 'An access token has already been set by an administrator in the plugin settings. Just connect for show the files.', 'external-files-from-google-drive' );
				}

				/* translators: %1$s will be replaced by a URL. */
				return sprintf( __( 'Your access token is already set <a href="%1$s">here</a>. Just connect for show the files.', 'external-files-from-google-drive' ), $this->get_config_url() );
			}

			// if access token is set per user.
			if ( $this->is_mode( 'user' ) ) {
				/* translators: %1$s will be replaced by a URL. */
				return sprintf( __( 'Your access token is already set <a href="%1$s">in your profile</a>. Just connect for show the files.', 'external-files-from-google-drive' ), $this->get_config_url() );
			}
		}

		// get URL to initiate the connection.
		$url = add_query_arg(
			array(
				'action' => 'eml_google_drive_init',
				'nonce'  => wp_create_nonce( 'eml-google-drive-initiate' ),
			),
			get_admin_url() . 'admin.php'
		);

		/* translators: %1$s will be replaced by a URL. */
		return sprintf( __( 'Get your access token <a href="%1$s">here</a>.', 'external-files-from-google-drive' ), $url );
	}

	/**
	 * Return the export object for this service.
	 *
	 * @return Export_Base|false
	 */
	public function get_export_object(): Export_Base|false {
		return Export::get_instance();
	}

	/**
	 * Add direct input of credentials as additional mode for Google Drive connection settings.
	 *
	 * @param array<string,string> $modes    The list of modes.
	 * @param object|null          $instance The service object, which requests the modes.
	 *
	 * @return array<string,string>
	 */
	public function add_direct_input_mode( array $modes, ?object $instance = null ): array {
		// bail if this is not our service.
		if ( ! is_null( $instance ) && $instance !== $this ) {
			return $modes;
		}

		// add the mode.
		$modes['direct_input'] = __( 'Direct input of API credentials', 'external-files-from-google-drive' );
		return $modes;
	}

	/**
	 * Encrypt a given value.
	 *
	 * @param string|null $value The value.
	 *
	 * @return string
	 */
	public function encrypt_value( ?string $value ): string {
		// bail if value is not a string.
		if ( ! is_string( $value ) ) {
			return '';
		}

		// bail if string is empty.
		if ( empty( $value ) ) {
			return '';
		}

		// return encrypted string.
		return Crypt::get_instance()->encrypt( $value );
	}

	/**
	 * Decrypt a given value.
	 *
	 * @param string|null $value The value.
	 *
	 * @return string
	 */
	public function decrypt_value( ?string $value ): string {
		// bail if value is not a string.
		if ( ! is_string( $value ) ) {
			return '';
		}

		// bail if string is empty.
		if ( empty( $value ) ) {
			return '';
		}

		// return encrypted string.
		return Crypt::get_instance()->decrypt( $value );
	}

	/**
	 * Return the definitions of the values, which could be defined via constants.
	 *
	 * Google Drive is using OAuth, so only the API credentials for the direct input could be defined via constants.
	 * The tokens are saved in the database, as they will be refreshed regularly.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_constant_field_definitions(): array {
		// bail if this service does not support constants.
		if ( ! $this->is_fields_via_constants_enabled() ) {
			return array();
		}

		// return the definitions.
		return array(
			'client_id'     => array(
				'name'       => 'client_id',
				'type'       => 'text',
				'label'      => __( 'Client ID', 'external-files-from-google-drive' ),
				'credential' => true,
			),
			'client_secret' => array(
				'name'       => 'client_secret',
				'type'       => 'password',
				'label'      => __( 'Client Secret', 'external-files-from-google-drive' ),
				'credential' => true,
			),
		);
	}

	/**
	 * Return the mode, which is used if the credentials are defined via constants: the direct input of API credentials.
	 *
	 * @return string
	 */
	protected function get_mode_for_constants(): string {
		return 'direct_input';
	}

	/**
	 * Return the value of a field defined via constant, if the main plugin supports this.
	 *
	 * Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @param string $field_name The name of the field.
	 *
	 * @return string|null
	 */
	private function get_constant_value_if_supported( string $field_name ): ?string {
		// bail if the main plugin does not support constants.
		if ( ! method_exists( $this, 'get_constant_value' ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return null;
		}

		// return the value.
		return $this->get_constant_value( $field_name );
	}

	/**
	 * Show a non-editable hint instead of a setting, if the value of the given field is defined via constant.
	 *
	 * @param Section $section    The section for the setting.
	 * @param string  $field_name The name of the field.
	 * @param string  $title      The title of the setting.
	 *
	 * @return bool True if the hint has been added, false if the setting should be added.
	 */
	protected function show_constant_hint( Section $section, string $field_name, string $title ): bool {
		// bail if the main plugin does not support this (requires "External Files in Media Library" 6.0.0 or newer).
		if ( ! method_exists( $this, 'add_constant_hint_setting' ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return false;
		}

		// add the hint, if the value is defined via constant.
		return $this->add_constant_hint_setting( $section, $field_name, $title );
	}

	/**
	 * The direct input method is only usable under following conditions:
	 *
	 * - The project does use a TLD for their domain.
	 * - The project is using an SSL-certificate.
	 *
	 * @return bool
	 */
	private function is_direct_input_available(): bool {
		// bail if no SSL is used.
		if ( ! is_ssl() ) {
			return false;
		}

		// get the host from the configured web-URL.
		$host = wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST );

		// bail if no host could be loaded.
		if ( empty( $host ) ) {
			return false;
		}

		// "localhost" itself is explicitly allowed by Google.
		if ( 'localhost' === $host ) {
			return true;
		}

		// reserved/special-use TLDs and hostnames that are never public
		// (RFC 2606, RFC 6762, plus common local-dev conventions).
		$reserved_tlds = array( 'local', 'test', 'example', 'invalid', 'localhost', 'internal', 'lan', 'home', 'corp', 'private' );

		// get the parts of the host name.
		$parts = explode( '.', $host );
		$tld   = strtolower( end( $parts ) );

		// bail if the TLD is not in the list.
		if ( in_array( $tld, $reserved_tlds, true ) ) {
			return false;
		}

		// must contain at least one dot with a real-looking TLD (avoid bare hostnames like "myserver").
		if ( count( $parts ) < 2 ) {
			return false;
		}

		// all ok.
		return true;
	}

	/**
	 * Return the config URL for each supported mode.
	 *
	 * @return string
	 */
	protected function get_config_url(): string {
		// if this is direct input mode, return the settings URL.
		if ( $this->is_mode( 'direct_input' ) ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return '';
			}
			return \ExternalFilesInMediaLibrary\Plugin\Settings::get_instance()->get_url( $this->get_settings_tab_slug(), $this->get_settings_subtab_slug() );
		}

		// otherwise use the global configuration URL.
		return parent::get_config_url();
	}

	/**
	 * Return whether this service supports the complete connection test (requires External Files in Media Library 6.0.0).
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @return bool
	 */
	public function supports_connection_test(): bool {
		return true;
	}

	/**
	 * Return the Google Drive service object for the connection test.
	 *
	 * @return Drive
	 * @throws \Exception If no client could be loaded (e.g. without access token).
	 */
	private function get_connection_test_service(): Drive {
		// get the client.
		$client = ( new Client( $this->get_access_token() ) )->get_client();

		// bail if no client could be loaded.
		if ( ! $client instanceof \ExternalFilesFromGoogleDrive\Dependencies\Google\Client ) {
			throw new \Exception( esc_html__( 'Your website is not connected with Google Drive. Connect it in the settings first.', 'external-files-from-google-drive' ) );
		}

		// return the service object.
		return new Drive( $client );
	}

	/**
	 * Return the ID of the folder for the connection test, empty for the main folder.
	 *
	 * @return string
	 */
	private function get_connection_test_folder_id(): string {
		// get the directory.
		$directory = $this->get_connection_test_directory();

		// return nothing for the main folder.
		if ( '' === $directory || $this->get_default_directory() === $directory ) {
			return '';
		}

		// return the ID like the export uses it.
		return str_replace( '/', '', $directory );
	}

	/**
	 * Log the given exception of the connection test and return a new exception with a short message.
	 *
	 * @param \Exception $e       The exception.
	 * @param string     $message The short message.
	 *
	 * @return \Exception
	 */
	private function get_connection_test_exception( \Exception $e, string $message ): \Exception {
		// log the details.
		Log::get_instance()->create( esc_html( $message ) . ' <code>' . esc_html( $e->getMessage() ) . '</code>', $this->get_url_mark(), 'error' );

		// return the exception with the short message.
		return new \Exception( $message, 0, $e );
	}

	/**
	 * Request the files of the folder and return the error, if this failed.
	 *
	 * This request shows also, whether Google Drive is reachable and accepts our token.
	 *
	 * @return \Exception|null
	 * @throws \Exception If the website is not connected.
	 */
	private function load_connection_test_files(): ?\Exception {
		// use the result of the steps before.
		if ( is_array( $this->connection_test_files ) ) {
			return $this->connection_test_error;
		}

		// get the service.
		$service = $this->get_connection_test_service();

		// create the query for some files of the folder.
		$query = array(
			'pageSize' => 100,
			'fields'   => 'files(id,name,size,trashed)',
		);
		if ( '' !== $this->get_connection_test_folder_id() ) {
			$query['q'] = "'" . $this->get_connection_test_folder_id() . "' in parents";
		}

		// list the folder.
		$this->connection_test_files = array();
		$this->connection_test_error = null;
		try {
			$this->connection_test_files = $service->files->listFiles( $query )->getFiles();
		} catch ( \Exception $e ) {
			$this->connection_test_error = $e;
		}
		return $this->connection_test_error;
	}

	/**
	 * Check whether Google Drive is reachable.
	 *
	 * Requires "External Files in Media Library" 7.0.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @return string|null
	 * @throws \Exception If the step failed.
	 */
	protected function test_connection_connect(): ?string {
		// forget the result of the last test.
		$this->connection_test_files = null;

		// get the result of the request. If the website is not connected, the next step reports it.
		try {
			$error = $this->load_connection_test_files();
		} catch ( \Exception $e ) {
			return null;
		}

		// bail if Google Drive could not be reached or has a problem.
		if ( $error instanceof NetworkExceptionInterface || ( $error instanceof Exception && $error->getCode() >= 500 ) ) {
			throw $this->get_connection_test_exception( $error, __( 'Google Drive could not be reached.', 'external-files-from-google-drive' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// return the message.
		return __( 'Google Drive is reachable.', 'external-files-from-google-drive' );
	}

	/**
	 * Check whether Google Drive accepts our token.
	 *
	 * Requires "External Files in Media Library" 7.0.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @return string|null
	 * @throws \Exception If the step failed.
	 */
	protected function test_connection_login(): ?string {
		// bail if the token is not valid (anymore).
		$error = $this->load_connection_test_files();
		if ( $error instanceof Exception && 401 === $error->getCode() ) {
			throw $this->get_connection_test_exception( $error, __( 'Google Drive does not accept the connection of your website anymore.', 'external-files-from-google-drive' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// return the message.
		return __( 'The access data are valid.', 'external-files-from-google-drive' );
	}

	/**
	 * List the folder in Google Drive for the connection test.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @return string
	 * @throws \Exception If the step failed.
	 */
	protected function test_connection_list(): string {
		// forget the result of the last test, as versions of the main plugin before 7.0.0 start with this step.
		if ( ! method_exists( parent::class, 'test_connection_connect' ) ) {
			$this->connection_test_files = null;
		}

		// bail if the folder could not be read.
		$error = $this->load_connection_test_files();
		if ( $error instanceof \Exception ) {
			throw $this->get_connection_test_exception( $error, __( 'The folder could not be read in Google Drive.', 'external-files-from-google-drive' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// return the message.
		return __( 'The folder could be read.', 'external-files-from-google-drive' );
	}

	/**
	 * Upload the test file to Google Drive.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param string $local_file The absolute path to the local test file.
	 * @param string $file_name  The name of the test file.
	 *
	 * @return string
	 * @throws \Exception If the step failed.
	 */
	protected function test_connection_upload( string $local_file, string $file_name ): string {
		// get the service.
		$service = $this->get_connection_test_service();

		// set the metadata of the file.
		$metadata = array(
			'name' => $file_name,
		);
		if ( '' !== $this->get_connection_test_folder_id() ) {
			$metadata['parents'] = array( $this->get_connection_test_folder_id() );
		}

		// upload the file.
		try {
			$result = $service->files->create(
				new DriveFile( $metadata ),
				array(
					'data'       => (string) Helper::get_wp_filesystem()->get_contents( $local_file ),
					'mimeType'   => 'text/plain',
					'uploadType' => 'multipart',
					'fields'     => 'id',
				)
			);
		} catch ( \Exception $e ) {
			throw $this->get_connection_test_exception( $e, __( 'The test file could not be uploaded to Google Drive.', 'external-files-from-google-drive' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// save the ID for the next steps.
		$this->connection_test_file_id = (string) $result->getId();

		// return the internal URL of the file.
		return $this->get_url_mark() . $this->connection_test_file_id;
	}

	/**
	 * Download the test file from Google Drive.
	 *
	 * Requires "External Files in Media Library" 7.0.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @param string $url       The URL of the uploaded file.
	 * @param string $file_name The name of the test file.
	 *
	 * @return string|null
	 * @throws \Exception If the step failed.
	 */
	protected function test_connection_download( string $url, string $file_name ): ?string {
		return $this->get_connection_test_content( $this->connection_test_file_id, $file_name );
	}

	/**
	 * Download a small existing file from Google Drive.
	 *
	 * Requires "External Files in Media Library" 7.0.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @return string|null
	 * @throws \Exception If the step failed.
	 */
	protected function test_connection_read(): ?string {
		// get the files with their size. Documents of Google have none.
		$files = array();
		$ids   = array();
		foreach ( (array) $this->connection_test_files as $file ) {
			if ( ! $file->getTrashed() ) {
				$files[ $file->getName() ] = absint( $file->getSize() );
				$ids[ $file->getName() ]   = $file->getId();
			}
		}

		// download the smallest one.
		$file_name = $this->get_connection_test_existing_file( $files );
		if ( ! is_null( $file_name ) ) {
			$this->get_connection_test_content( $ids[ $file_name ], $file_name );
		}
		return $file_name;
	}

	/**
	 * Return the content of a file for the connection test.
	 *
	 * @param string $file_id   The ID of the file.
	 * @param string $file_name The name of the file.
	 *
	 * @return string
	 * @throws \Exception If the file could not be downloaded.
	 */
	private function get_connection_test_content( string $file_id, string $file_name ): string {
		try {
			$response = $this->get_connection_test_service()->files->get( $file_id, array( 'alt' => 'media' ) );
			return $response instanceof ResponseInterface ? (string) $response->getBody() : '';
		} catch ( \Exception $e ) {
			/* translators: %1$s will be replaced by a file name. */
			throw $this->get_connection_test_exception( $e, sprintf( __( 'The file %1$s could not be downloaded.', 'external-files-from-google-drive' ), $file_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Return the free storage space in Google Drive.
	 *
	 * Requires "External Files in Media Library" 7.0.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @return int|null
	 */
	protected function test_connection_free_space(): ?int {
		$quota = $this->get_connection_test_service()->about->get( array( 'fields' => 'storageQuota(limit,usage)' ) )->getStorageQuota();

		// accounts without limit have no value for it.
		return is_numeric( $quota->getLimit() ) ? (int) $quota->getLimit() - (int) $quota->getUsage() : null;
	}

	/**
	 * Return what the user could do to solve a problem, which the connection test has found.
	 *
	 * Requires "External Files in Media Library" 7.0.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @param string $name The problem.
	 *
	 * @return string
	 */
	protected function get_connection_test_hint( string $name ): string {
		return match ( $name ) {
			'connect' => __( 'Try it again later. If it still does not work, ask your hosting provider whether your website is allowed to connect to Google Drive.', 'external-files-from-google-drive' ),
			'login', 'access' => __( 'Connect your website with Google Drive again in the settings.', 'external-files-from-google-drive' ),
			'list', 'upload', 'download', 'delete' => __( 'Check whether the folder still exists in Google Drive and the connected account is allowed to edit it.', 'external-files-from-google-drive' ),
			default => parent::get_connection_test_hint( $name ),
		};
	}

	/**
	 * Return whether the test file is public available.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param string $url The URL of the uploaded file.
	 *
	 * @return bool|null
	 */
	protected function test_connection_public( string $url ): ?bool {
		try {
			return $this->is_file_public( new DriveFile( array( 'id' => $this->connection_test_file_id ) ), $this->get_connection_test_service() );
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Delete the test file in Google Drive.
	 *
	 * @since 1.4.0 Available since 1.4.0.
	 *
	 * @param string $url       The URL of the uploaded file.
	 * @param string $file_name The name of the test file.
	 *
	 * @return void
	 * @throws \Exception If the step failed.
	 */
	protected function test_connection_delete( string $url, string $file_name ): void {
		try {
			$this->get_connection_test_service()->files->delete( $this->connection_test_file_id );
		} catch ( \Exception $e ) {
			throw $this->get_connection_test_exception( $e, __( 'The test file could not be deleted in Google Drive.', 'external-files-from-google-drive' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Return further search terms of this service, separated by commas (e.g. for the command palette).
	 *
	 * Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @return string
	 */
	protected function get_keywords(): string {
		return 'Google, Google Drive, cloud';
	}

	/**
	 * Return the help for the setup of this service.
	 *
	 * @return array{intro?: string, steps?: array<int,string>, hints?: array<int,string>, code?: array{label: string, content: string, hint?: string}, links?: array<int,array{label: string, url: string}>}
	 */
	public function get_setup_guide(): array {
		return array(
			'intro' => __( 'You do not need to enter access data for Google Drive: connect it via the button, sign in with your Google account and allow the access to your files.', 'external-files-from-google-drive' ),
			'steps' => array(
				__( 'Use the Google account, whose files you would like to use.', 'external-files-from-google-drive' ),
				__( 'To use only a folder, enter its ID. You find it in the address of the folder in your browser, after <code>/folders/</code>.', 'external-files-from-google-drive' ),
			),
			'hints' => array(
				__( 'Alternatively you can use your own OAuth client of a Google Cloud project with enabled Google Drive API (type "Web application"). Enter its client ID and client secret in the settings and add the redirect URL shown there to the client.', 'external-files-from-google-drive' ),
			),
			'links' => array(
				array(
					'label' => __( 'Google Cloud console', 'external-files-from-google-drive' ),
					'url'   => 'https://console.cloud.google.com/apis/credentials',
				),
				array(
					'label' => __( 'OAuth 2.0 for web server applications', 'external-files-from-google-drive' ),
					'url'   => 'https://developers.google.com/identity/protocols/oauth2/web-server',
				),
			),
		);
	}
}
