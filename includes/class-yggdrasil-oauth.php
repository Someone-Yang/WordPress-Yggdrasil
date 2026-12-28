<?php
/**
 * OAuth 2.0 / OpenID Connect 登录（Yggdrasil Connect）。
 *
 * 在传统 Yggdrasil Auth Server（启动器直接提交用户名与密码）之外，
 * 按 Yggdrasil Connect 草案实现 OAuth 2.0 授权，使启动器通过浏览器
 * 完成授权，从而不需要接触 WordPress 账号密码。
 *
 * 协议参考：
 * - https://github.com/yushijinhun/authlib-injector/issues/268
 * - RFC 6749 / RFC 6750 / RFC 7636 / RFC 8628 / OpenID Connect Core 1.0
 *
 * @package WordPress-Yggdrasil
 */

defined( 'ABSPATH' ) || exit;

/**
 * Yggdrasil Connect 服务端实现。
 */
class Yggdrasil_OAuth {

    /** 授权页面短代码。 */
    const SHORTCODE = 'yggdrasil_oauth';

    /** 授权页面 slug。 */
    const PAGE_SLUG = 'yggdrasil-oauth';

    /** 授权页面 ID 选项名。 */
    const OPTION_PAGE_ID = 'ygg_oauth_page_id';

    /** OAuth 签名私钥选项名（与皮肤签名密钥分离）。 */
    const OPTION_PRIVATE_KEY = 'ygg_oauth_private_key';

    /** 授权页面表单 nonce。 */
    const NONCE_ACTION = 'yggdrasil_oauth_action';
    const NONCE_FIELD = 'ygg_oauth_nonce';

    /** 预置公用客户端标识。 */
    const SHARED_CLIENT_ID = 'wordpress-yggdrasil';

    /** 权限范围。 */
    const SCOPE_OPENID    = 'openid';
    const SCOPE_PROFILE   = 'profile';
    const SCOPE_OFFLINE   = 'offline_access';
    const SCOPE_SELECT    = 'Yggdrasil.PlayerProfiles.Select';
    const SCOPE_READ      = 'Yggdrasil.PlayerProfiles.Read';
    const SCOPE_JOIN      = 'Yggdrasil.Server.Join';

    /** 授权类型。 */
    const GRANT_AUTH_CODE = 'authorization_code';
    const GRANT_DEVICE    = 'urn:ietf:params:oauth:grant-type:device_code';
    const GRANT_REFRESH   = 'refresh_token';

    /** 默认有效期（秒）。 */
    const AUTH_CODE_TTL       = 600;      // 授权代码 10 分钟。
    const DEVICE_CODE_TTL     = 300;      // 设备代码 5 分钟。
    const DEVICE_POLL_INTERVAL = 5;       // 设备代码轮询间隔。
    const REFRESH_TOKEN_TTL   = 2592000;  // 刷新令牌 30 天。

    /**
     * 签名密钥缓存。
     *
     * @var array|null
     */
    private static $key_cache = null;

    /**
     * 页面处理错误信息（供本次请求渲染）。
     *
     * @var string
     */
    private $page_error = '';

    /**
     * 注册钩子。
     */
    public function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
        add_shortcode( self::SHORTCODE, [ $this, 'render_shortcode' ] );
        add_action( 'template_redirect', [ $this, 'maybe_handle_page_request' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'maybe_enqueue_assets' ] );
        add_action( 'admin_init', [ __CLASS__, 'maybe_create_page' ] );
    }

    // ---------- 基础状态 ----------

    /**
     * OAuth 登录是否已启用。
     *
     * @return bool
     */
    public static function is_enabled() {
        if ( class_exists( 'Yggdrasil_Settings' ) && method_exists( 'Yggdrasil_Settings', 'get_oauth_enabled' ) ) {
            return (bool) Yggdrasil_Settings::get_oauth_enabled();
        }

        $value = get_option( 'yggdrasil_oauth_enabled', '1' );

        return in_array( (string) $value, [ '1', 'true', 'on', 'yes' ], true );
    }

    /**
     * 是否具备签发 ID 令牌的能力（PHP openssl 可用且密钥可用）。
     *
     * @return bool
     */
    public static function is_available() {
        if ( ! function_exists( 'openssl_pkey_new' ) || ! function_exists( 'openssl_sign' ) ) {
            return false;
        }

        $key = self::get_key_pair();

        return ! is_wp_error( $key );
    }

    /**
     * 预置公用客户端 ID。
     *
     * @return string
     */
    public static function get_shared_client_id() {
        $client_id = (string) apply_filters( 'yggdrasil_oauth_shared_client_id', self::SHARED_CLIENT_ID );

        return '' !== $client_id ? $client_id : self::SHARED_CLIENT_ID;
    }

    /**
     * 支持的权限范围列表。
     *
     * @return string[]
     */
    public static function get_scopes_supported() {
        $scopes = [
            self::SCOPE_OPENID,
            self::SCOPE_PROFILE,
            self::SCOPE_OFFLINE,
            self::SCOPE_SELECT,
            self::SCOPE_READ,
            self::SCOPE_JOIN,
        ];

        return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'yggdrasil_oauth_scopes_supported', $scopes ) ) ) );
    }

    /**
     * OpenID 提供者标识符（issuer）。
     *
     * 始终使用不带查询参数的地址；站点未启用伪静态时，发现文档地址
     * 仍通过 rest_url() 生成（可能带 rest_route 查询参数），但 issuer 本身保持干净。
     *
     * @return string
     */
    public static function get_issuer() {
        return untrailingslashit( home_url( '/wp-json/yggdrasil/v1' ) );
    }

    /**
     * OpenID 提供者元数据（发现文档）地址。
     *
     * @return string
     */
    public static function get_discovery_url() {
        return rest_url( 'yggdrasil/v1/.well-known/openid-configuration' );
    }

    /**
     * 授权端点地址（前台授权页面）。
     *
     * @return string
     */
    public static function get_authorization_endpoint() {
        return self::get_page_url();
    }

    /**
     * 设备授权端点地址。
     *
     * @return string
     */
    public static function get_device_authorization_endpoint() {
        return rest_url( 'yggdrasil/v1/oauth/device_code' );
    }

    /**
     * 令牌端点地址。
     *
     * @return string
     */
    public static function get_token_endpoint() {
        return rest_url( 'yggdrasil/v1/oauth/token' );
    }

    /**
     * 用户信息端点地址。
     *
     * @return string
     */
    public static function get_userinfo_endpoint() {
        return rest_url( 'yggdrasil/v1/oauth/userinfo' );
    }

    /**
     * JWKS 地址。
     *
     * @return string
     */
    public static function get_jwks_uri() {
        return rest_url( 'yggdrasil/v1/oauth/jwks' );
    }

    // ---------- 页面管理 ----------

    /**
     * 确保授权页面存在，并记录页面 ID。
     *
     * @param bool $force 为 true 时重新校验页面（内容缺失短代码则恢复）。
     * @return int 页面 ID，失败返回 0。
     */
    public static function maybe_create_page( $force = false ) {
        $page_id = (int) get_option( self::OPTION_PAGE_ID, 0 );

        if ( $page_id > 0 ) {
            $page = get_post( $page_id );
            if ( self::is_valid_page( $page ) ) {
                if ( $force && false === strpos( (string) $page->post_content, '[' . self::SHORTCODE ) ) {
                    wp_update_post(
                        [
                            'ID'           => $page_id,
                            'post_content' => '[' . self::SHORTCODE . ']',
                        ]
                    );
                }
                return $page_id;
            }
        }

        $existing = get_page_by_path( self::PAGE_SLUG, OBJECT, 'page' );
        if ( self::is_valid_page( $existing ) ) {
            $existing_id = (int) $existing->ID;
            update_option( self::OPTION_PAGE_ID, $existing_id );
            return $existing_id;
        }

        $new_id = wp_insert_post(
            [
                'post_title'   => '授权登录',
                'post_content' => '[' . self::SHORTCODE . ']',
                'post_status'  => 'publish',
                'post_type'    => 'page',
                'post_name'    => self::PAGE_SLUG,
            ],
            true
        );

        if ( is_wp_error( $new_id ) || ! $new_id ) {
            return 0;
        }

        update_option( self::OPTION_PAGE_ID, (int) $new_id );

        return (int) $new_id;
    }

    /**
     * 授权页面地址。
     *
     * @return string 失败时返回空串。
     */
    public static function get_page_url() {
        $page_id = (int) get_option( self::OPTION_PAGE_ID, 0 );
        if ( $page_id > 0 ) {
            $page = get_post( $page_id );
            if ( self::is_valid_page( $page ) ) {
                return (string) get_permalink( $page_id );
            }
        }

        $page_id = self::maybe_create_page();

        return $page_id > 0 ? (string) get_permalink( $page_id ) : '';
    }

    /**
     * 判断传入对象是否为未删除的页面。
     *
     * @param mixed $page 页面对象或其它值。
     * @return bool
     */
    private static function is_valid_page( $page ) {
        return is_object( $page )
            && isset( $page->post_type, $page->post_status )
            && 'page' === $page->post_type
            && 'publish' === $page->post_status;
    }

    /**
     * 在包含授权短代码的页面上加载样式。
     */
    public function maybe_enqueue_assets() {
        if ( ! is_singular() ) {
            return;
        }

        $post = get_post();
        if ( is_object( $post ) && has_shortcode( (string) $post->post_content, self::SHORTCODE ) ) {
            $this->enqueue_assets();
        }
    }

    /**
     * 入队授权页面样式。
     */
    private function enqueue_assets() {
        wp_enqueue_style(
            'yggdrasil-oauth',
            YGGDRASIL_PLUGIN_URL . 'assets/css/yggdrasil-oauth.css',
            [],
            YGGDRASIL_VERSION
        );
    }

    // ---------- REST 路由 ----------

    /**
     * 注册发现文档、JWKS、设备授权、令牌与用户信息端点。
     */
    public function register_routes() {
        $namespace = 'yggdrasil/v1';

        register_rest_route(
            $namespace,
            '/.well-known/openid-configuration',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'handle_discovery' ],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            $namespace,
            '/oauth/jwks',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'handle_jwks' ],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            $namespace,
            '/oauth/device_code',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'handle_device_authorization' ],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            $namespace,
            '/oauth/token',
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'handle_token' ],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            $namespace,
            '/oauth/userinfo',
            [
                'methods'             => 'GET, POST',
                'callback'            => [ $this, 'handle_userinfo' ],
                'permission_callback' => '__return_true',
            ]
        );
    }

    /**
     * 检查 OAuth 功能状态；返回错误响应或 null。
     *
     * @param int $status 不可用时的状态码。
     * @return WP_REST_Response|null
     */
    private function check_available( $status = 503 ) {
        if ( ! self::is_enabled() ) {
            return $this->error_response( 'invalid_request', 'OAuth login is disabled.', 404 );
        }

        if ( ! self::is_available() ) {
            return $this->error_response( 'server_error', 'OAuth signing key is unavailable (PHP openssl is required).', $status );
        }

        return null;
    }

    /**
     * GET /.well-known/openid-configuration
     *
     * @param WP_REST_Request $request 请求对象。
     * @return WP_REST_Response
     */
    public function handle_discovery( $request ) {
        $unavailable = $this->check_available();
        if ( $unavailable ) {
            return $unavailable;
        }

        $data = [
            'issuer'                                => self::get_issuer(),
            'device_authorization_endpoint'         => self::get_device_authorization_endpoint(),
            'token_endpoint'                        => self::get_token_endpoint(),
            'userinfo_endpoint'                     => self::get_userinfo_endpoint(),
            'jwks_uri'                              => self::get_jwks_uri(),
            'scopes_supported'                      => self::get_scopes_supported(),
            'subject_types_supported'               => [ 'public' ],
            'id_token_signing_alg_values_supported' => [ 'RS256' ],
            'response_types_supported'              => [ 'code' ],
            'grant_types_supported'                 => [ self::GRANT_AUTH_CODE, self::GRANT_REFRESH, self::GRANT_DEVICE ],
            'code_challenge_methods_supported'      => [ 'S256' ],
            'token_endpoint_auth_methods_supported' => [ 'none' ],
            'shared_client_id'                      => self::get_shared_client_id(),
            'claims_supported'                      => [
                'sub',
                'aud',
                'iss',
                'iat',
                'exp',
                'selectedProfile',
                'availableProfiles',
                'preferred_username',
                'name',
            ],
        ];

        $authorization_endpoint = self::get_authorization_endpoint();
        if ( '' !== $authorization_endpoint ) {
            $data['authorization_endpoint'] = $authorization_endpoint;
        }

        return new WP_REST_Response( $data, 200 );
    }

    /**
     * GET /oauth/jwks
     *
     * @param WP_REST_Request $request 请求对象。
     * @return WP_REST_Response
     */
    public function handle_jwks( $request ) {
        $unavailable = $this->check_available();
        if ( $unavailable ) {
            return $unavailable;
        }

        $jwk = self::get_jwk();
        if ( empty( $jwk ) ) {
            return $this->error_response( 'server_error', 'OAuth signing key is unavailable.', 503 );
        }

        return new WP_REST_Response( [ 'keys' => [ $jwk ] ], 200 );
    }

    /**
     * POST /oauth/device_code
     *
     * RFC 8628 设备授权端点。
     *
     * @param WP_REST_Request $request 请求对象。
     * @return WP_REST_Response
     */
    public function handle_device_authorization( $request ) {
        $unavailable = $this->check_available();
        if ( $unavailable ) {
            return $unavailable;
        }

        $params    = $this->get_request_params( $request );
        $client_id = $this->get_string_param( $params, 'client_id' );
        if ( ! $this->is_valid_client( $client_id ) ) {
            return $this->error_response( 'invalid_client', 'Unknown client_id.', 401 );
        }

        $scope = $this->get_string_param( $params, 'scope' );
        $scopes = $this->normalize_scopes( $scope );
        if ( is_wp_error( $scopes ) ) {
            return $this->error_response( 'invalid_scope', $scopes->get_error_message(), 400 );
        }

        $page_url = self::get_page_url();
        if ( '' === $page_url ) {
            return $this->error_response( 'server_error', 'Authorization page is unavailable.', 500 );
        }

        $this->cleanup_expired();

        $device_code  = bin2hex( random_bytes( 32 ) );
        $user_code    = $this->generate_user_code();
        $normalized   = $this->normalize_user_code( $user_code );
        $ttl          = $this->get_device_code_ttl();
        $repository   = Yggdrasil_DB::oauth_devices_table();
        global $wpdb;

        $inserted = $wpdb->insert(
            $repository,
            [
                'device_code_hash' => hash( 'sha256', $device_code ),
                'user_code_hash'   => hash( 'sha256', $normalized ),
                'client_id'        => self::get_shared_client_id(),
                'scopes'           => implode( ' ', $scopes ),
                'status'           => 'pending',
                'user_id'          => 0,
                'profile_id'       => 0,
                'expires'          => gmdate( 'Y-m-d H:i:s', time() + $ttl ),
                'poll_interval'    => self::DEVICE_POLL_INTERVAL,
                'created'          => gmdate( 'Y-m-d H:i:s', time() ),
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%s' ]
        );

        if ( false === $inserted ) {
            return $this->error_response( 'server_error', 'Unable to store device code.', 500 );
        }

        $display_code = $this->format_user_code( $normalized );

        return new WP_REST_Response(
            [
                'device_code'               => $device_code,
                'user_code'                 => $display_code,
                'verification_uri'          => $page_url,
                'verification_uri_complete' => add_query_arg( 'user_code', $display_code, $page_url ),
                'expires_in'                => (int) $ttl,
                'interval'                  => (int) self::DEVICE_POLL_INTERVAL,
            ],
            200
        );
    }

    /**
     * POST /oauth/token
     *
     * 令牌端点：授权代码、设备代码与刷新令牌。
     *
     * @param WP_REST_Request $request 请求对象。
     * @return WP_REST_Response
     */
    public function handle_token( $request ) {
        $unavailable = $this->check_available();
        if ( $unavailable ) {
            return $unavailable;
        }

        $params     = $this->get_request_params( $request );
        $grant_type = $this->get_string_param( $params, 'grant_type' );
        $client_id  = $this->get_string_param( $params, 'client_id' );

        if ( ! $this->is_valid_client( $client_id ) ) {
            return $this->error_response( 'invalid_client', 'Unknown client_id.', 401 );
        }

        switch ( $grant_type ) {
            case self::GRANT_AUTH_CODE:
                return $this->handle_token_authorization_code( $params, $client_id );

            case self::GRANT_DEVICE:
                return $this->handle_token_device_code( $params, $client_id );

            case self::GRANT_REFRESH:
                return $this->handle_token_refresh_token( $params, $client_id );
        }

        return $this->error_response( 'unsupported_grant_type', 'Unsupported grant_type.', 400 );
    }

    /**
     * 授权代码换取令牌。
     *
     * @param array  $params    请求参数。
     * @param string $client_id 客户端标识。
     * @return WP_REST_Response
     */
    private function handle_token_authorization_code( $params, $client_id ) {
        $code          = $this->get_string_param( $params, 'code' );
        $redirect_uri  = $this->get_string_param( $params, 'redirect_uri' );
        $code_verifier = $this->get_string_param( $params, 'code_verifier' );

        if ( '' === $code || '' === $redirect_uri || '' === $code_verifier ) {
            return $this->error_response( 'invalid_request', 'Missing code, redirect_uri or code_verifier.', 400 );
        }

        global $wpdb;
        $table = Yggdrasil_DB::oauth_codes_table();
        $row   = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$table} WHERE code_hash = %s", hash( 'sha256', $code ) )
        );

        if ( ! $row ) {
            return $this->error_response( 'invalid_grant', 'Invalid authorization code.', 400 );
        }

        // 授权代码一次性使用：无论后续校验是否成功都立即删除。
        $wpdb->delete( $table, [ 'id' => (int) $row->id ], [ '%d' ] );

        if ( strtotime( (string) $row->expires . ' UTC' ) < time() ) {
            return $this->error_response( 'invalid_grant', 'Authorization code expired.', 400 );
        }

        if ( (string) $row->client_id !== $client_id ) {
            return $this->error_response( 'invalid_grant', 'Authorization code was issued to another client.', 400 );
        }

        if ( (string) $row->redirect_uri !== $redirect_uri ) {
            return $this->error_response( 'invalid_grant', 'redirect_uri mismatch.', 400 );
        }

        if ( ! $this->verify_pkce( $code_verifier, (string) $row->code_challenge, (string) $row->code_challenge_method ) ) {
            return $this->error_response( 'invalid_grant', 'PKCE verification failed.', 400 );
        }

        $user_id = (int) $row->user_id;
        if ( ! $this->is_active_user( $user_id ) ) {
            return $this->error_response( 'invalid_grant', 'The user is no longer allowed to use Yggdrasil login.', 400 );
        }

        $scopes = $this->scopes_from_string( (string) $row->scopes );
        $profile_id = (int) $row->profile_id;
        if ( $this->scopes_require_profile( $scopes ) ) {
            $profile = Yggdrasil_Profiles::get( $profile_id );
            if ( ! $profile || (int) $profile->user_id !== $user_id ) {
                return $this->error_response( 'invalid_grant', 'The selected profile is no longer available.', 400 );
            }
        } else {
            $profile_id = 0;
        }

        $issued = $this->issue_tokens( $user_id, $client_id, $scopes, $profile_id, self::GRANT_AUTH_CODE, (string) $row->nonce );
        if ( is_wp_error( $issued ) ) {
            return $this->error_response( 'server_error', $issued->get_error_message(), 500 );
        }

        return $this->token_response( $issued );
    }

    /**
     * 设备代码轮询换取令牌。
     *
     * @param array  $params    请求参数。
     * @param string $client_id 客户端标识。
     * @return WP_REST_Response
     */
    private function handle_token_device_code( $params, $client_id ) {
        $device_code = $this->get_string_param( $params, 'device_code' );
        if ( '' === $device_code ) {
            return $this->error_response( 'invalid_request', 'device_code is required.', 400 );
        }

        global $wpdb;
        $table = Yggdrasil_DB::oauth_devices_table();
        $row   = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$table} WHERE device_code_hash = %s", hash( 'sha256', $device_code ) )
        );

        if ( ! $row ) {
            return $this->error_response( 'invalid_grant', 'Unknown device_code.', 400 );
        }

        if ( (string) $row->client_id !== $client_id ) {
            return $this->error_response( 'invalid_grant', 'device_code was issued to another client.', 400 );
        }

        if ( $this->is_row_expired( $row ) ) {
            $wpdb->delete( $table, [ 'id' => (int) $row->id ], [ '%d' ] );
            return $this->error_response( 'expired_token', 'The device code has expired.', 400 );
        }

        if ( 'pending' === (string) $row->status ) {
            $wpdb->update(
                $table,
                [ 'last_polled' => gmdate( 'Y-m-d H:i:s', time() ) ],
                [ 'id' => (int) $row->id ],
                [ '%s' ],
                [ '%d' ]
            );

            return $this->error_response( 'authorization_pending', 'The user has not yet completed authorization.', 400 );
        }

        if ( 'denied' === (string) $row->status ) {
            $wpdb->delete( $table, [ 'id' => (int) $row->id ], [ '%d' ] );
            return $this->error_response( 'access_denied', 'The user denied the authorization request.', 400 );
        }

        if ( 'approved' !== (string) $row->status ) {
            return $this->error_response( 'invalid_grant', 'Invalid device authorization state.', 400 );
        }

        $user_id = (int) $row->user_id;
        if ( ! $this->is_active_user( $user_id ) ) {
            $wpdb->delete( $table, [ 'id' => (int) $row->id ], [ '%d' ] );
            return $this->error_response( 'invalid_grant', 'The user is no longer allowed to use Yggdrasil login.', 400 );
        }

        $scopes     = $this->scopes_from_string( (string) $row->scopes );
        $profile_id = (int) $row->profile_id;
        if ( $this->scopes_require_profile( $scopes ) ) {
            $profile = Yggdrasil_Profiles::get( $profile_id );
            if ( ! $profile || (int) $profile->user_id !== $user_id ) {
                $wpdb->delete( $table, [ 'id' => (int) $row->id ], [ '%d' ] );
                return $this->error_response( 'invalid_grant', 'The selected profile is no longer available.', 400 );
            }
        } else {
            $profile_id = 0;
        }

        $issued = $this->issue_tokens( $user_id, $client_id, $scopes, $profile_id, self::GRANT_DEVICE );
        if ( is_wp_error( $issued ) ) {
            return $this->error_response( 'server_error', $issued->get_error_message(), 500 );
        }

        $wpdb->delete( $table, [ 'id' => (int) $row->id ], [ '%d' ] );

        return $this->token_response( $issued );
    }

    /**
     * 刷新令牌换取新令牌。
     *
     * @param array  $params    请求参数。
     * @param string $client_id 客户端标识。
     * @return WP_REST_Response
     */
    private function handle_token_refresh_token( $params, $client_id ) {
        $refresh_token = $this->get_string_param( $params, 'refresh_token' );
        if ( '' === $refresh_token ) {
            return $this->error_response( 'invalid_request', 'refresh_token is required.', 400 );
        }

        global $wpdb;
        $tokens_table = Yggdrasil_DB::tokens_table();
        $row          = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$tokens_table} WHERE refresh_token_hash = %s AND oauth_client_id <> %s",
                hash( 'sha256', $refresh_token ),
                ''
            )
        );

        if ( ! $row ) {
            return $this->error_response( 'invalid_grant', 'Invalid refresh token.', 400 );
        }

        if ( (string) $row->oauth_client_id !== $client_id ) {
            return $this->error_response( 'invalid_grant', 'refresh_token was issued to another client.', 400 );
        }

        if ( empty( $row->refresh_expires ) || strtotime( (string) $row->refresh_expires . ' UTC' ) < time() ) {
            return $this->error_response( 'invalid_grant', 'Refresh token expired.', 400 );
        }

        $user_id = (int) $row->user_id;
        if ( ! $this->is_active_user( $user_id ) ) {
            return $this->error_response( 'invalid_grant', 'The user is no longer allowed to use Yggdrasil login.', 400 );
        }

        $scopes = $this->scopes_from_string( (string) $row->scopes );
        $profile_id = (int) $row->profile_id;
        if ( $this->scopes_require_profile( $scopes ) ) {
            $profile = Yggdrasil_Profiles::get( $profile_id );
            if ( ! $profile || (int) $profile->user_id !== $user_id ) {
                return $this->error_response( 'invalid_grant', 'The selected profile is no longer available.', 400 );
            }
        } else {
            $profile_id = 0;
        }

        $now           = time();
        $access_ttl    = $this->get_access_token_ttl();
        $access_token  = $this->generate_access_token();
        $expires       = gmdate( 'Y-m-d H:i:s', $now + $access_ttl );

        $new_refresh_token   = '';
        $new_refresh_hash    = '';
        $new_refresh_expires = null;
        if ( in_array( self::SCOPE_OFFLINE, $scopes, true ) ) {
            $new_refresh_token   = bin2hex( random_bytes( 32 ) );
            $new_refresh_hash    = hash( 'sha256', $new_refresh_token );
            $new_refresh_expires = gmdate( 'Y-m-d H:i:s', $now + $this->get_refresh_token_ttl() );
        }

        $updated = $wpdb->update(
            $tokens_table,
            [
                'access_token'       => $access_token,
                'client_token'       => '',
                'expires'            => $expires,
                'refresh_token_hash' => $new_refresh_hash,
                'refresh_expires'    => $new_refresh_expires,
            ],
            [ 'id' => (int) $row->id ],
            [ '%s', '%s', '%s', '%s', '%s' ],
            [ '%d' ]
        );

        if ( false === $updated ) {
            return $this->error_response( 'server_error', 'Unable to refresh access token.', 500 );
        }

        $id_token = '';
        if ( in_array( self::SCOPE_OPENID, $scopes, true ) ) {
            $id_token = $this->build_id_token( $user_id, $client_id, $scopes, $profile_id, $now + $access_ttl );
            if ( '' === $id_token ) {
                return $this->error_response( 'server_error', 'Unable to sign ID token.', 500 );
            }
        }

        return $this->token_response(
            [
                'access_token'  => $access_token,
                'expires_in'    => $access_ttl,
                'refresh_token' => $new_refresh_token,
                'id_token'      => $id_token,
                'scope'         => implode( ' ', $scopes ),
            ]
        );
    }

    /**
     * GET /oauth/userinfo
     *
     * OpenID Connect 用户信息端点（同时可用于验证访问令牌有效性）。
     *
     * @param WP_REST_Request $request 请求对象。
     * @return WP_REST_Response
     */
    public function handle_userinfo( $request ) {
        $unavailable = $this->check_available();
        if ( $unavailable ) {
            return $unavailable;
        }

        $token = $this->get_bearer_token( $request );
        if ( '' === $token ) {
            return $this->userinfo_error( 'invalid_token', 'Access token is missing.', 401 );
        }

        $row = $this->get_oauth_token_row( $token );
        if ( ! $row ) {
            return $this->userinfo_error( 'invalid_token', 'Invalid or expired access token.', 401 );
        }

        $user_id = (int) $row->user_id;
        if ( ! $this->is_active_user( $user_id ) ) {
            return $this->userinfo_error( 'invalid_token', 'The user is no longer allowed to use Yggdrasil login.', 401 );
        }

        $scopes = $this->scopes_from_string( (string) $row->scopes );
        if ( ! in_array( self::SCOPE_OPENID, $scopes, true ) ) {
            return $this->userinfo_error( 'insufficient_scope', 'The openid scope is required.', 403 );
        }

        $claims = [
            'sub' => (string) $user_id,
            'aud' => (string) $row->oauth_client_id,
        ];

        $profile_id = (int) $row->profile_id;
        if ( $profile_id > 0 && in_array( self::SCOPE_SELECT, $scopes, true ) ) {
            $profile = Yggdrasil_Profiles::get( $profile_id );
            if ( $profile && (int) $profile->user_id === $user_id ) {
                $claims['selectedProfile'] = $this->profile_claim( $profile );
            }
        }

        if ( in_array( self::SCOPE_READ, $scopes, true ) ) {
            $claims['availableProfiles'] = $this->available_profile_claims( $user_id );
        }

        if ( in_array( self::SCOPE_PROFILE, $scopes, true ) ) {
            $user = get_user_by( 'id', $user_id );
            if ( $user ) {
                $claims['preferred_username'] = (string) $user->user_login;
                $claims['name']               = (string) $user->display_name;
            }
        }

        $response = new WP_REST_Response( $claims, 200 );
        $response->header( 'Cache-Control', 'no-store' );
        $response->header( 'Pragma', 'no-cache' );

        return $response;
    }

    /**
     * 构建带 WWW-Authenticate 的 userinfo 错误响应。
     *
     * @param string $code    错误类型。
     * @param string $message 错误描述。
     * @param int    $status  状态码。
     * @return WP_REST_Response
     */
    private function userinfo_error( $code, $message, $status ) {
        $response = $this->error_response( $code, $message, $status );
        $response->header( 'WWW-Authenticate', 'Bearer error="' . $code . '", error_description="' . $message . '"' );

        return $response;
    }

    // ---------- 令牌签发 ----------

    /**
     * 为授权结果签发访问令牌、刷新令牌与 ID 令牌。
     *
     * @param int      $user_id   用户 ID。
     * @param string   $client_id 客户端标识。
     * @param string[] $scopes    权限范围。
     * @param int      $profile_id 绑定档案 ID（0 表示未绑定）。
     * @param string   $grant_type 授权类型。
     * @param string   $nonce     OIDC nonce（授权代码流可选）。
     * @return array|WP_Error
     */
    private function issue_tokens( $user_id, $client_id, $scopes, $profile_id, $grant_type, $nonce = '' ) {
        global $wpdb;

        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) {
            return new WP_Error( 'server_error', 'Invalid user.' );
        }

        $now         = time();
        $access_ttl  = $this->get_access_token_ttl();
        $expires_in  = $access_ttl;
        $access_token = $this->generate_access_token();

        $refresh_token   = '';
        $refresh_hash    = '';
        $refresh_expires = null;
        if ( in_array( self::SCOPE_OFFLINE, $scopes, true ) ) {
            $refresh_token   = bin2hex( random_bytes( 32 ) );
            $refresh_hash    = hash( 'sha256', $refresh_token );
            $refresh_expires = gmdate( 'Y-m-d H:i:s', $now + $this->get_refresh_token_ttl() );
        }

        $this->prune_user_tokens( $user_id );

        $data = [
            'user_id'          => $user_id,
            'access_token'     => $access_token,
            'client_token'     => '',
            'profile_id'       => (int) $profile_id,
            'expires'          => gmdate( 'Y-m-d H:i:s', $now + $access_ttl ),
            'created'          => gmdate( 'Y-m-d H:i:s', $now ),
            'oauth_client_id'  => $client_id,
            'scopes'           => implode( ' ', $scopes ),
            'grant_type'       => $grant_type,
            'refresh_token_hash' => $refresh_hash,
        ];
        $formats = [ '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ];

        if ( null !== $refresh_expires ) {
            $data['refresh_expires'] = $refresh_expires;
            $formats[]               = '%s';
        }

        $inserted = $wpdb->insert( Yggdrasil_DB::tokens_table(), $data, $formats );
        if ( false === $inserted ) {
            return new WP_Error( 'server_error', 'Unable to store access token.' );
        }

        $id_token = '';
        if ( in_array( self::SCOPE_OPENID, $scopes, true ) ) {
            $id_token = $this->build_id_token( $user_id, $client_id, $scopes, $profile_id, $now + $access_ttl, $nonce );
            if ( '' === $id_token ) {
                return new WP_Error( 'server_error', 'Unable to sign ID token.' );
            }
        }

        return [
            'access_token'  => $access_token,
            'expires_in'    => $expires_in,
            'refresh_token' => $refresh_token,
            'id_token'      => $id_token,
            'scope'         => implode( ' ', $scopes ),
        ];
    }

    /**
     * 构建 ID 令牌（JWT，RS256）。
     *
     * @param int      $user_id    用户 ID。
     * @param string   $client_id  客户端标识。
     * @param string[] $scopes     权限范围。
     * @param int      $profile_id 绑定档案 ID。
     * @param int      $expires_at 过期时间戳。
     * @param string   $nonce       OIDC nonce（可选）。
     * @return string 失败时返回空串。
     */
    private function build_id_token( $user_id, $client_id, $scopes, $profile_id, $expires_at, $nonce = '' ) {
        $now = time();

        $claims = [
            'iss' => self::get_issuer(),
            'sub' => (string) $user_id,
            'aud' => (string) $client_id,
            'iat' => (int) $now,
            'exp' => (int) $expires_at,
        ];

        if ( '' !== (string) $nonce ) {
            $claims['nonce'] = (string) $nonce;
        }

        if ( in_array( self::SCOPE_SELECT, $scopes, true ) && (int) $profile_id > 0 ) {
            $profile = Yggdrasil_Profiles::get( (int) $profile_id );
            if ( $profile && (int) $profile->user_id === (int) $user_id ) {
                $claims['selectedProfile'] = $this->profile_claim( $profile );
            }
        }

        if ( in_array( self::SCOPE_READ, $scopes, true ) ) {
            $claims['availableProfiles'] = $this->available_profile_claims( $user_id );
        }

        if ( in_array( self::SCOPE_PROFILE, $scopes, true ) ) {
            $user = get_user_by( 'id', $user_id );
            if ( $user ) {
                $claims['preferred_username'] = (string) $user->user_login;
                $claims['name']               = (string) $user->display_name;
            }
        }

        return $this->sign_jwt( $claims );
    }

    /**
     * 档案声明（不含皮肤属性）。
     *
     * @param object $profile 档案。
     * @return array
     */
    private function profile_claim( $profile ) {
        return [
            'id'   => (string) $profile->uuid,
            'name' => (string) $profile->name,
        ];
    }

    /**
     * 用户全部档案的声明列表。
     *
     * @param int $user_id 用户 ID。
     * @return array
     */
    private function available_profile_claims( $user_id ) {
        $claims = [];
        foreach ( Yggdrasil_Profiles::get_for_user( $user_id ) as $profile ) {
            $claims[] = $this->profile_claim( $profile );
        }

        return $claims;
    }

    /**
     * 限制每用户令牌数量并清理最旧的令牌。
     *
     * @param int $user_id 用户 ID。
     */
    private function prune_user_tokens( $user_id ) {
        global $wpdb;

        $table      = Yggdrasil_DB::tokens_table();
        $max_tokens = class_exists( 'Yggdrasil_Settings' )
            ? (int) Yggdrasil_Settings::get_max_tokens( $user_id )
            : (int) apply_filters( 'yggdrasil_max_tokens_per_user', 10, $user_id );
        $max_tokens = max( 1, $max_tokens );

        $existing = (int) $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d", $user_id )
        );

        if ( $existing >= $max_tokens ) {
            $excess  = $existing - $max_tokens + 1;
            $old_ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT id FROM {$table} WHERE user_id = %d ORDER BY id ASC LIMIT %d",
                    $user_id,
                    $excess
                )
            );

            foreach ( (array) $old_ids as $old_id ) {
                $wpdb->delete( $table, [ 'id' => (int) $old_id ], [ '%d' ] );
            }
        }
    }

    /**
     * 生成唯一的访问令牌。
     *
     * @return string
     */
    private function generate_access_token() {
        global $wpdb;

        $table = Yggdrasil_DB::tokens_table();
        for ( $i = 0; $i < 5; $i++ ) {
            $token = bin2hex( random_bytes( 32 ) );
            $found = $wpdb->get_var(
                $wpdb->prepare( "SELECT id FROM {$table} WHERE access_token = %s", $token )
            );
            if ( empty( $found ) ) {
                return $token;
            }
        }

        return bin2hex( random_bytes( 32 ) );
    }

    /**
     * 令牌响应。
     *
     * @param array $data 令牌数据。
     * @return WP_REST_Response
     */
    private function token_response( $data ) {
        $body = [
            'token_type'   => 'Bearer',
            'expires_in'   => (int) $data['expires_in'],
            'access_token' => (string) $data['access_token'],
            'scope'        => isset( $data['scope'] ) ? (string) $data['scope'] : '',
        ];

        if ( ! empty( $data['refresh_token'] ) ) {
            $body['refresh_token'] = (string) $data['refresh_token'];
        }

        if ( ! empty( $data['id_token'] ) ) {
            $body['id_token'] = (string) $data['id_token'];
        }

        $response = new WP_REST_Response( $body, 200 );
        $response->header( 'Cache-Control', 'no-store' );
        $response->header( 'Pragma', 'no-cache' );

        return $response;
    }

    /**
     * 查询有效的 OAuth 访问令牌行。
     *
     * @param string $access_token 访问令牌。
     * @return object|null
     */
    private function get_oauth_token_row( $access_token ) {
        global $wpdb;

        $table = Yggdrasil_DB::tokens_table();
        $row   = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE access_token = %s AND expires > UTC_TIMESTAMP()",
                $access_token
            )
        );

        if ( $row && isset( $row->oauth_client_id ) && '' !== (string) $row->oauth_client_id ) {
            return $row;
        }

        return null;
    }

    /**
     * 判断用户存在且仍被允许使用 Yggdrasil。
     *
     * @param int $user_id 用户 ID。
     * @return bool
     */
    private function is_active_user( $user_id ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 || ! get_user_by( 'id', $user_id ) ) {
            return false;
        }

        if ( class_exists( 'Yggdrasil_Settings' ) ) {
            return (bool) Yggdrasil_Settings::is_user_allowed( $user_id );
        }

        return true;
    }

    // ---------- 授权页面处理 ----------

    /**
     * 在授权页面渲染前处理 POST 表单。
     */
    public function maybe_handle_page_request() {
        if ( is_admin() || ! is_singular() ) {
            return;
        }

        $post = get_post();
        if ( ! is_object( $post ) || ! has_shortcode( (string) $post->post_content, self::SHORTCODE ) ) {
            return;
        }

        if ( ! self::is_enabled() || ! self::is_available() ) {
            return;
        }

        nocache_headers();

        // 授权页面属于敏感交互页面：禁止被嵌入框架，避免点击劫持；同时避免授权码经 Referer 泄露。
        if ( ! headers_sent() ) {
            header( 'X-Frame-Options: DENY' );
            header( "Content-Security-Policy: frame-ancestors 'none'" );
            header( 'Referrer-Policy: no-referrer' );
            header( 'X-Content-Type-Options: nosniff' );
        }

        if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) {
            $this->handle_page_post();
        }
    }

    /**
     * 处理授权页面 POST 请求。
     */
    private function handle_page_post() {
        if ( ! is_user_logged_in() ) {
            wp_safe_redirect( wp_login_url( $this->current_url() ) );
            exit;
        }

        $nonce = isset( $_POST[ self::NONCE_FIELD ] ) && is_string( $_POST[ self::NONCE_FIELD ] )
            ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) )
            : '';

        if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
            $this->page_error = '请求已过期，请刷新页面后重试。';
            return;
        }

        $action = isset( $_POST['ygg_oauth_action'] ) && is_string( $_POST['ygg_oauth_action'] )
            ? sanitize_key( wp_unslash( $_POST['ygg_oauth_action'] ) )
            : '';

        switch ( $action ) {
            case 'device_lookup':
                $this->handle_device_lookup_post();
                break;

            case 'device_decision':
                $this->handle_device_decision_post();
                break;

            case 'authorize_decision':
                $this->handle_authorize_decision_post();
                break;

            default:
                $this->page_error = '未知操作。';
                break;
        }
    }

    /**
     * 处理授权码输入表单。
     */
    private function handle_device_lookup_post() {
        $code = isset( $_POST['ygg_user_code'] ) && is_string( $_POST['ygg_user_code'] )
            ? $this->normalize_user_code( wp_unslash( $_POST['ygg_user_code'] ) )
            : '';

        if ( '' === $code ) {
            $this->page_error = '请输入有效的授权码。';
            return;
        }

        $row = $this->get_device_row_by_code( $code );
        if ( ! $row || $this->is_row_expired( $row ) ) {
            $this->page_error = '授权码无效或已过期。';
            return;
        }

        wp_safe_redirect( add_query_arg( 'user_code', $this->format_user_code( $code ), self::get_page_url() ) );
        exit;
    }

    /**
     * 处理设备代码授权的同意/拒绝。
     */
    private function handle_device_decision_post() {
        $decision = isset( $_POST['ygg_oauth_decision'] ) && is_string( $_POST['ygg_oauth_decision'] )
            ? sanitize_key( wp_unslash( $_POST['ygg_oauth_decision'] ) )
            : '';

        $code = isset( $_POST['ygg_user_code'] ) && is_string( $_POST['ygg_user_code'] )
            ? $this->normalize_user_code( wp_unslash( $_POST['ygg_user_code'] ) )
            : '';

        $row = '' !== $code ? $this->get_device_row_by_code( $code ) : null;
        if ( ! $row || $this->is_row_expired( $row ) || 'pending' !== (string) $row->status ) {
            $this->page_error = '授权请求已失效，请重新在启动器中发起登录。';
            return;
        }

        if ( 'approve' !== $decision && 'deny' !== $decision ) {
            $this->page_error = '未知操作。';
            return;
        }

        $user_id = get_current_user_id();
        $scopes  = $this->scopes_from_string( (string) $row->scopes );
        $profile = null;

        if ( 'approve' === $decision ) {
            $profile_id = isset( $_POST['ygg_profile_id'] ) ? absint( wp_unslash( $_POST['ygg_profile_id'] ) ) : 0;
            $resolved   = $this->resolve_selected_profile( $user_id, $profile_id, $scopes );
            if ( is_wp_error( $resolved ) ) {
                $this->page_error = $resolved->get_error_message();
                return;
            }
            $profile = $resolved;
        }

        global $wpdb;
        $table  = Yggdrasil_DB::oauth_devices_table();
        $status = ( 'approve' === $decision ) ? 'approved' : 'denied';

        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                SET status = %s, user_id = %d, profile_id = %d
                WHERE id = %d AND status = %s AND expires > UTC_TIMESTAMP()",
                $status,
                $user_id,
                $profile ? (int) $profile->id : 0,
                (int) $row->id,
                'pending'
            )
        );

        if ( 1 !== (int) $updated ) {
            $this->page_error = '授权请求已失效，请重新在启动器中发起登录。';
            return;
        }

        wp_safe_redirect(
            add_query_arg(
                'ygg_oauth_done',
                'approved' === $status ? 'approved' : 'denied',
                self::get_page_url()
            )
        );
        exit;
    }

    /**
     * 处理授权代码流的同意/拒绝。
     */
    private function handle_authorize_decision_post() {
        $decision = isset( $_POST['ygg_oauth_decision'] ) && is_string( $_POST['ygg_oauth_decision'] )
            ? sanitize_key( wp_unslash( $_POST['ygg_oauth_decision'] ) )
            : '';

        if ( 'approve' !== $decision && 'deny' !== $decision ) {
            $this->page_error = '未知操作。';
            return;
        }

        $request = $this->validate_authorize_request();
        if ( is_wp_error( $request ) ) {
            $this->page_error = $request->get_error_message();
            return;
        }

        if ( 'deny' === $decision ) {
            $args = [
                'error'             => 'access_denied',
                'error_description' => 'The resource owner denied the request.',
            ];
            if ( '' !== $request['state'] ) {
                $args['state'] = $request['state'];
            }
            $this->redirect_to_client( $request['redirect_uri'], $args );
        }

        $user_id = get_current_user_id();
        $scopes  = $request['scopes'];
        $profile_id = isset( $_POST['ygg_profile_id'] ) ? absint( wp_unslash( $_POST['ygg_profile_id'] ) ) : 0;
        $resolved   = $this->resolve_selected_profile( $user_id, $profile_id, $scopes );
        if ( is_wp_error( $resolved ) ) {
            $this->page_error = $resolved->get_error_message();
            return;
        }

        $code = bin2hex( random_bytes( 32 ) );

        global $wpdb;
        $table    = Yggdrasil_DB::oauth_codes_table();
        $inserted = $wpdb->insert(
            $table,
            [
                'code_hash'             => hash( 'sha256', $code ),
                'client_id'             => self::get_shared_client_id(),
                'user_id'               => $user_id,
                'profile_id'            => $resolved ? (int) $resolved->id : 0,
                'scopes'                => implode( ' ', $scopes ),
                'redirect_uri'          => $request['redirect_uri'],
                'code_challenge'        => $request['code_challenge'],
                'code_challenge_method' => $request['code_challenge_method'],
                'nonce'                 => $request['nonce'],
                'expires'               => gmdate( 'Y-m-d H:i:s', time() + $this->get_auth_code_ttl() ),
                'created'               => gmdate( 'Y-m-d H:i:s', time() ),
            ],
            [ '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
        );

        if ( false === $inserted ) {
            $this->page_error = '无法保存授权请求，请稍后重试。';
            return;
        }

        $args = [ 'code' => $code ];
        if ( '' !== $request['state'] ) {
            $args['state'] = $request['state'];
        }

        $this->redirect_to_client( $request['redirect_uri'], $args );
    }

    /**
     * 跳转回应用回调地址并附加查询参数。
     *
     * 该地址已通过 is_valid_redirect_uri() 校验，因此这里使用 wp_redirect()
     * 而不是会限制目标域名的 wp_safe_redirect()。
     *
     * @param string $redirect_uri 回调地址。
     * @param array  $args         查询参数。
     */
    private function redirect_to_client( $redirect_uri, $args ) {
        $filtered = [];
        foreach ( $args as $key => $value ) {
            if ( null !== $value && '' !== $value ) {
                $filtered[ $key ] = $value;
            }
        }

        $url = empty( $filtered ) ? $redirect_uri : add_query_arg( $filtered, $redirect_uri );
        wp_redirect( $url, 302 );
        exit;
    }

    /**
     * 校验授权代码流请求参数。
     *
     * @return array|WP_Error
     */
    private function validate_authorize_request() {
        $client_id             = isset( $_GET['client_id'] ) && is_string( $_GET['client_id'] ) ? trim( wp_unslash( $_GET['client_id'] ) ) : '';
        $redirect_uri          = isset( $_GET['redirect_uri'] ) && is_string( $_GET['redirect_uri'] ) ? trim( wp_unslash( $_GET['redirect_uri'] ) ) : '';
        $response_type         = isset( $_GET['response_type'] ) && is_string( $_GET['response_type'] ) ? trim( wp_unslash( $_GET['response_type'] ) ) : '';
        $scope                 = isset( $_GET['scope'] ) && is_string( $_GET['scope'] ) ? trim( wp_unslash( $_GET['scope'] ) ) : '';
        $state                 = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? (string) wp_unslash( $_GET['state'] ) : '';
        $code_challenge        = isset( $_GET['code_challenge'] ) && is_string( $_GET['code_challenge'] ) ? trim( wp_unslash( $_GET['code_challenge'] ) ) : '';
        $code_challenge_method = isset( $_GET['code_challenge_method'] ) && is_string( $_GET['code_challenge_method'] ) ? strtoupper( trim( wp_unslash( $_GET['code_challenge_method'] ) ) ) : '';
        $nonce                 = isset( $_GET['nonce'] ) && is_string( $_GET['nonce'] ) ? (string) wp_unslash( $_GET['nonce'] ) : '';

        if ( ! $this->is_valid_client( $client_id ) ) {
            return new WP_Error( 'invalid_client', '未知的应用标识（client_id）。' );
        }

        if ( ! $this->is_valid_redirect_uri( $redirect_uri ) ) {
            return new WP_Error( 'invalid_request', '回调地址无效：仅支持 https 地址或 localhost 回环地址。' );
        }

        if ( 'code' !== $response_type ) {
            return new WP_Error( 'unsupported_response_type', '仅支持 response_type=code。' );
        }

        $scopes = $this->normalize_scopes( $scope );
        if ( is_wp_error( $scopes ) ) {
            return $scopes;
        }

        if ( ! $this->is_valid_pkce_challenge( $code_challenge, $code_challenge_method ) ) {
            return new WP_Error( 'invalid_request', '公共客户端必须使用 PKCE（code_challenge_method=S256）。' );
        }

        if ( strlen( $state ) > 512 ) {
            return new WP_Error( 'invalid_request', 'state 参数过长。' );
        }

        if ( strlen( $nonce ) > 255 ) {
            return new WP_Error( 'invalid_request', 'nonce 参数过长。' );
        }

        return [
            'client_id'             => $client_id,
            'redirect_uri'          => $redirect_uri,
            'scope'                 => $scope,
            'scopes'                => $scopes,
            'state'                 => $state,
            'code_challenge'        => $code_challenge,
            'code_challenge_method' => $code_challenge_method,
            'nonce'                 => $nonce,
        ];
    }

    /**
     * 校验客户端标识。
     *
     * @param string $client_id 客户端标识。
     * @return bool
     */
    private function is_valid_client( $client_id ) {
        return '' !== $client_id && hash_equals( self::get_shared_client_id(), (string) $client_id );
    }

    /**
     * 校验回调地址。
     *
     * 公用客户端没有预先登记的回调地址，按 Yggdrasil Connect 草案允许
     * 任意 https 地址以及 localhost 回环地址；同时要求授权代码流使用 PKCE。
     *
     * @param string $uri 回调地址。
     * @return bool
     */
    private function is_valid_redirect_uri( $uri ) {
        if ( '' === $uri || false !== strpos( $uri, '#' ) ) {
            return false;
        }

        $parts = wp_parse_url( $uri );
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
            return false;
        }

        if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
            return false;
        }

        $scheme = strtolower( (string) $parts['scheme'] );
        if ( 'https' === $scheme ) {
            return true;
        }

        if ( 'http' === $scheme ) {
            $host = strtolower( trim( (string) $parts['host'], '[]' ) );
            return in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true );
        }

        return false;
    }

    /**
     * 规范化并校验权限范围。
     *
     * @param string $scope 空格分隔的权限范围。
     * @return string[]|WP_Error
     */
    private function normalize_scopes( $scope ) {
        $supported = self::get_scopes_supported();
        $parts     = preg_split( '/\s+/', trim( (string) $scope ) );
        if ( ! is_array( $parts ) ) {
            $parts = [];
        }

        $parts = array_values( array_unique( array_filter( $parts, 'strlen' ) ) );
        if ( empty( $parts ) ) {
            $parts = [ self::SCOPE_OPENID ];
        }

        foreach ( $parts as $part ) {
            if ( ! in_array( $part, $supported, true ) ) {
                return new WP_Error( 'invalid_scope', '不支持的权限范围：' . $part );
            }
        }

        $has_openid = in_array( self::SCOPE_OPENID, $parts, true );
        $has_ygg    = false;
        foreach ( $parts as $part ) {
            if ( 0 === strpos( $part, 'Yggdrasil.' ) ) {
                $has_ygg = true;
                break;
            }
        }

        if ( $has_ygg && ! $has_openid ) {
            return new WP_Error( 'invalid_scope', 'Yggdrasil 权限范围必须同时申请 openid。' );
        }

        if ( in_array( self::SCOPE_SELECT, $parts, true ) && in_array( self::SCOPE_READ, $parts, true ) ) {
            return new WP_Error( 'invalid_scope', '不能同时申请 Select 与 Read 权限范围。' );
        }

        if ( in_array( self::SCOPE_JOIN, $parts, true ) && ! in_array( self::SCOPE_SELECT, $parts, true ) ) {
            return new WP_Error( 'invalid_scope', 'Yggdrasil.Server.Join 必须与 Yggdrasil.PlayerProfiles.Select 一起申请。' );
        }

        return $parts;
    }

    /**
     * 字符串形式的权限范围转数组。
     *
     * @param string $scopes 空格分隔的权限范围。
     * @return string[]
     */
    private function scopes_from_string( $scopes ) {
        $parts = preg_split( '/\s+/', trim( (string) $scopes ) );
        if ( ! is_array( $parts ) ) {
            return [];
        }

        return array_values( array_unique( array_filter( $parts, 'strlen' ) ) );
    }

    /**
     * 权限范围是否要求绑定游戏角色。
     *
     * @param string[] $scopes 权限范围。
     * @return bool
     */
    private function scopes_require_profile( $scopes ) {
        return in_array( self::SCOPE_SELECT, $scopes, true );
    }

    /**
     * 校验 PKCE 挑战格式。
     *
     * @param string $challenge 挑战值。
     * @param string $method    方法。
     * @return bool
     */
    private function is_valid_pkce_challenge( $challenge, $method ) {
        return 'S256' === strtoupper( (string) $method )
            && (bool) preg_match( '/^[A-Za-z0-9_-]{43}$/', (string) $challenge );
    }

    /**
     * 校验 PKCE 校验值。
     *
     * @param string $verifier  校验值。
     * @param string $challenge 已保存的挑战值。
     * @param string $method    方法。
     * @return bool
     */
    private function verify_pkce( $verifier, $challenge, $method ) {
        if ( 'S256' !== strtoupper( (string) $method ) ) {
            return false;
        }

        if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', (string) $verifier ) ) {
            return false;
        }

        $computed = self::base64url_encode( hash( 'sha256', (string) $verifier, true ) );

        return hash_equals( (string) $challenge, $computed );
    }

    /**
     * 解析选择的档案。
     *
     * @param int      $user_id    用户 ID。
     * @param int      $profile_id 档案 ID。
     * @param string[] $scopes     权限范围。
     * @return object|null|WP_Error
     */
    private function resolve_selected_profile( $user_id, $profile_id, $scopes ) {
        if ( ! $this->scopes_require_profile( $scopes ) ) {
            return null;
        }

        $profile_id = absint( $profile_id );
        if ( $profile_id <= 0 ) {
            return new WP_Error( 'invalid_request', '请选择要授权的游戏角色。' );
        }

        $profile = Yggdrasil_Profiles::get( $profile_id );
        if ( ! $profile || (int) $profile->user_id !== (int) $user_id ) {
            return new WP_Error( 'invalid_request', '所选游戏角色不属于当前用户。' );
        }

        return $profile;
    }

    // ---------- 授权页面渲染 ----------

    /**
     * 短代码 [yggdrasil_oauth] 输出。
     *
     * @return string
     */
    public function render_shortcode() {
        $this->enqueue_assets();

        if ( ! self::is_enabled() ) {
            return $this->notice_html( 'info', '站点已关闭 OAuth 2.0 登录。' );
        }

        if ( ! self::is_available() ) {
            return $this->notice_html( 'error', '站点未启用 PHP openssl 扩展，暂时无法使用 OAuth 2.0 登录。' );
        }

        $html = '';
        if ( '' !== $this->page_error ) {
            $html .= $this->notice_html( 'error', $this->page_error );
        }

        if ( ! is_user_logged_in() ) {
            return $html . $this->render_login_html();
        }

        $user = wp_get_current_user();
        if ( ! $this->is_active_user( $user->ID ) ) {
            return $html . $this->notice_html( 'error', '当前账号没有使用 Yggdrasil 登录的权限。' );
        }

        $done = isset( $_GET['ygg_oauth_done'] ) && is_string( $_GET['ygg_oauth_done'] )
            ? sanitize_key( wp_unslash( $_GET['ygg_oauth_done'] ) )
            : '';
        if ( '' !== $done ) {
            if ( 'approved' === $done ) {
                return $html . $this->notice_html( 'success', '已授权。现在可以返回启动器完成登录。' );
            }
            if ( 'denied' === $done ) {
                return $html . $this->notice_html( 'info', '已拒绝本次授权。' );
            }
        }

        $flow = 'device';
        if ( isset( $_GET['client_id'] ) || isset( $_GET['redirect_uri'] ) || isset( $_GET['response_type'] ) ) {
            $flow = 'authorize';
        }

        if ( 'authorize' === $flow ) {
            return $html . $this->render_authorize_flow( $user );
        }

        return $html . $this->render_device_flow( $user );
    }

    /**
     * 未登录时的登录表单。
     *
     * @return string
     */
    private function render_login_html() {
        $form = wp_login_form(
            [
                'echo'           => false,
                'redirect'       => $this->current_url(),
                'form_id'        => 'yggdrasil-oauth-login',
                'label_username' => '用户名或邮箱',
                'label_password' => '密码',
                'label_remember' => '记住我',
                'label_log_in'   => '登录',
            ]
        );

        return '<div class="yggdrasil-oauth__card">'
            . '<h2>登录以继续授权</h2>'
            . '<p class="yggdrasil-oauth__hint">登录在当前 WordPress 站点完成；用户名和密码不会发送给 Minecraft 启动器。'
            . '如果站点启用了两步验证或单点登录插件，会在此处正常生效。</p>'
            . $form
            . '</div>';
    }

    /**
     * 授权代码流渲染。
     *
     * @param WP_User $user 当前用户。
     * @return string
     */
    private function render_authorize_flow( $user ) {
        $request = $this->validate_authorize_request();
        if ( is_wp_error( $request ) ) {
            return $this->notice_html( 'error', $request->get_error_message() );
        }

        $profiles = $this->ensure_profiles( $user );
        if ( is_wp_error( $profiles ) ) {
            return $this->notice_html( 'error', $profiles->get_error_message() );
        }

        $needs_profile = $this->scopes_require_profile( $request['scopes'] );

        return $this->consent_html(
            'authorize_decision',
            [],
            $request['scopes'],
            $profiles,
            $needs_profile,
            $request['redirect_uri']
        );
    }

    /**
     * 设备代码流渲染。
     *
     * @param WP_User $user 当前用户。
     * @return string
     */
    private function render_device_flow( $user ) {
        $user_code = isset( $_GET['user_code'] ) && is_string( $_GET['user_code'] )
            ? $this->normalize_user_code( wp_unslash( $_GET['user_code'] ) )
            : '';

        if ( '' === $user_code ) {
            return $this->render_device_entry_html() . $this->render_device_instructions();
        }

        $row = $this->get_device_row_by_code( $user_code );
        if ( ! $row ) {
            return $this->notice_html( 'error', '授权码无效，请检查后重新输入。' )
                . $this->render_device_entry_html();
        }

        if ( $this->is_row_expired( $row ) ) {
            return $this->notice_html( 'error', '授权码已过期，请回到启动器重新发起登录。' )
                . $this->render_device_entry_html();
        }

        if ( 'approved' === (string) $row->status ) {
            return $this->notice_html( 'success', '该授权码已完成授权，可以返回启动器。' );
        }

        if ( 'denied' === (string) $row->status ) {
            return $this->notice_html( 'info', '该授权码已被拒绝。如非本人操作，请忽略。' );
        }

        if ( 'pending' !== (string) $row->status ) {
            return $this->notice_html( 'error', '该授权请求状态异常，请回到启动器重新发起登录。' );
        }

        $scopes        = $this->scopes_from_string( (string) $row->scopes );
        $profiles      = $this->ensure_profiles( $user );
        if ( is_wp_error( $profiles ) ) {
            return $this->notice_html( 'error', $profiles->get_error_message() );
        }
        $needs_profile = $this->scopes_require_profile( $scopes );

        return $this->consent_html(
            'device_decision',
            [ 'ygg_user_code' => $this->format_user_code( $user_code ) ],
            $scopes,
            $profiles,
            $needs_profile,
            ''
        );
    }

    /**
     * 授权码输入表单。
     *
     * @return string
     */
    private function render_device_entry_html() {
        $html  = '<div class="yggdrasil-oauth__card">';
        $html .= '<h2>输入授权码</h2>';
        $html .= '<p class="yggdrasil-oauth__hint">请填写启动器中显示的授权码。</p>';
        $html .= '<form method="post" action="">';
        $html .= wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false, false );
        $html .= '<input type="hidden" name="ygg_oauth_action" value="device_lookup" />';
        $html .= '<p><label for="ygg-user-code">授权码</label><br />';
        $html .= '<input type="text" id="ygg-user-code" name="ygg_user_code" class="regular-text" '
            . 'autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" placeholder="ABCD-EFGH" /></p>';
        $html .= '<p><button type="submit" class="yggdrasil-oauth__button yggdrasil-oauth__button--primary">继续</button></p>';
        $html .= '</form></div>';

        return $html;
    }

    /**
     * 设备代码流说明。
     *
     * @return string
     */
    private function render_device_instructions() {
        return '<p class="yggdrasil-oauth__hint">授权码由 Minecraft 启动器生成。'
            . '本页面只用于确认你的授权意愿，不会要求你向启动器提供 WordPress 密码。</p>';
    }

    /**
     * 同意授权表单。
     *
     * @param string   $action       提交动作。
     * @param array    $hidden       额外隐藏字段。
     * @param string[] $scopes       权限范围。
     * @param object[] $profiles     可用档案。
     * @param bool     $needs_profile 是否需要选择档案。
     * @param string   $redirect_uri 回调地址（授权代码流）。
     * @return string
     */
    private function consent_html( $action, $hidden, $scopes, $profiles, $needs_profile, $redirect_uri ) {
        $html  = '<div class="yggdrasil-oauth__card">';
        $html .= '<h2>授权登录</h2>';
        $html .= '<p class="yggdrasil-oauth__app">应用：<code>' . esc_html( self::get_shared_client_id() ) . '</code></p>';
        $html .= '<p class="yggdrasil-oauth__hint">这是站点预置的公用应用，任何支持 Yggdrasil Connect 的启动器都可以使用该标识。'
            . '请确认你刚刚在启动器中发起了登录，并核对下方权限。</p>';

        if ( '' !== $redirect_uri ) {
            $html .= '<p class="yggdrasil-oauth__redirect">回调地址：<code>' . esc_html( $redirect_uri ) . '</code></p>';
        }

        $html .= '<h3>请求的权限</h3><ul class="yggdrasil-oauth__scopes">';
        foreach ( $scopes as $scope ) {
            $html .= '<li>' . esc_html( $this->scope_label( $scope ) ) . ' <code>' . esc_html( $scope ) . '</code></li>';
        }
        $html .= '</ul>';

        $html .= '<form method="post" action="">';
        $html .= wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false, false );
        $html .= '<input type="hidden" name="ygg_oauth_action" value="' . esc_attr( $action ) . '" />';
        foreach ( $hidden as $name => $value ) {
            $html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
        }

        if ( $needs_profile ) {
            $html .= '<h3>选择游戏角色</h3>';
            $html .= $this->profile_radios_html( $profiles );
        }

        $html .= '<p class="yggdrasil-oauth__actions">';
        $html .= '<button type="submit" name="ygg_oauth_decision" value="approve" class="yggdrasil-oauth__button yggdrasil-oauth__button--primary">授权</button> ';
        $html .= '<button type="submit" name="ygg_oauth_decision" value="deny" class="yggdrasil-oauth__button">拒绝</button>';
        $html .= '</p></form></div>';

        return $html;
    }

    /**
     * 档案单选框。
     *
     * @param object[] $profiles 档案列表。
     * @return string
     */
    private function profile_radios_html( $profiles ) {
        if ( empty( $profiles ) ) {
            return '<p>' . esc_html( '当前账号还没有游戏角色，请先在「游戏档案」页面创建。' ) . '</p>';
        }

        $selected_id = 0;
        foreach ( $profiles as $profile ) {
            if ( ! empty( $profile->is_default ) ) {
                $selected_id = (int) $profile->id;
                break;
            }
        }
        if ( $selected_id <= 0 ) {
            $selected_id = (int) $profiles[0]->id;
        }

        $html = '<fieldset class="yggdrasil-oauth__profiles">';
        foreach ( $profiles as $profile ) {
            $id    = (int) $profile->id;
            $html .= '<label class="yggdrasil-oauth__profile">';
            $html .= '<input type="radio" name="ygg_profile_id" value="' . esc_attr( (string) $id ) . '" '
                . checked( $selected_id, $id, false ) . ' /> ';
            $html .= esc_html( (string) $profile->name ) . ' ';
            $html .= '<code>' . esc_html( (string) $profile->uuid ) . '</code>';
            $html .= '</label>';
        }
        $html .= '</fieldset>';

        return $html;
    }

    /**
     * 确保用户拥有至少一个档案。
     *
     * @param WP_User $user 用户。
     * @return object[]|WP_Error
     */
    private function ensure_profiles( $user ) {
        $profiles = Yggdrasil_Profiles::get_for_user( $user->ID );
        if ( empty( $profiles ) ) {
            $created = Yggdrasil_Profiles::get_or_create_for_user( $user->ID, (string) $user->user_login );
            if ( is_wp_error( $created ) ) {
                return new WP_Error( 'server_error', '无法创建游戏角色：' . $created->get_error_message() );
            }
            $profiles = Yggdrasil_Profiles::get_for_user( $user->ID );
        }

        if ( empty( $profiles ) ) {
            return new WP_Error( 'server_error', '当前账号没有可用的游戏角色。' );
        }

        return $profiles;
    }

    /**
     * 权限范围的中文说明。
     *
     * @param string $scope 权限范围。
     * @return string
     */
    private function scope_label( $scope ) {
        $labels = [
            self::SCOPE_OPENID    => '登录并确认你的身份（签发 ID 令牌）',
            self::SCOPE_PROFILE   => '读取昵称等基础用户资料',
            self::SCOPE_OFFLINE   => '在你授权后保持登录（签发刷新令牌）',
            self::SCOPE_SELECT    => '选择并绑定一个 Minecraft 游戏角色',
            self::SCOPE_READ      => '读取你名下全部 Minecraft 游戏角色信息',
            self::SCOPE_JOIN      => '使用绑定的角色加入 Minecraft 多人游戏服务器',
        ];

        return isset( $labels[ $scope ] ) ? $labels[ $scope ] : $scope;
    }

    /**
     * 提示信息 HTML。
     *
     * @param string $type    success|error|info。
     * @param string $message 提示内容。
     * @return string
     */
    private function notice_html( $type, $message ) {
        $type = in_array( $type, [ 'success', 'error', 'info' ], true ) ? $type : 'info';

        return '<div class="yggdrasil-oauth__notice yggdrasil-oauth__notice--' . esc_attr( $type ) . '">'
            . esc_html( $message ) . '</div>';
    }

    /**
     * 当前授权页面地址（保留 OAuth 请求参数）。
     *
     * @return string
     */
    private function current_url() {
        $base = self::get_page_url();
        if ( '' === $base ) {
            return home_url( '/' );
        }

        $args = [];
        $keys = [
            'client_id',
            'redirect_uri',
            'response_type',
            'scope',
            'state',
            'code_challenge',
            'code_challenge_method',
            'user_code',
            'prompt',
        ];
        foreach ( $keys as $key ) {
            if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
                $args[ $key ] = wp_unslash( $_GET[ $key ] );
            }
        }

        return empty( $args ) ? $base : add_query_arg( $args, $base );
    }

    // ---------- 设备代码工具 ----------

    /**
     * 生成用户代码（显示为 XXXX-XXXX）。
     *
     * @return string
     */
    private function generate_user_code() {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max      = strlen( $alphabet ) - 1;

        global $wpdb;
        $table = Yggdrasil_DB::oauth_devices_table();

        for ( $attempt = 0; $attempt < 10; $attempt++ ) {
            $code = '';
            for ( $i = 0; $i < 8; $i++ ) {
                $code .= $alphabet[ wp_rand( 0, $max ) ];
            }

            $found = $wpdb->get_var(
                $wpdb->prepare( "SELECT id FROM {$table} WHERE user_code_hash = %s", hash( 'sha256', $code ) )
            );
            if ( empty( $found ) ) {
                return $this->format_user_code( $code );
            }
        }

        return $this->format_user_code( $code );
    }

    /**
     * 规范化用户代码：去分隔符、转大写，返回 8 位代码或空串。
     *
     * @param string $code 用户输入。
     * @return string
     */
    private function normalize_user_code( $code ) {
        $normalized = preg_replace( '/[^A-Z0-9]/', '', strtoupper( trim( (string) $code ) ) );
        if ( ! is_string( $normalized ) || 8 !== strlen( $normalized ) ) {
            return '';
        }

        return $normalized;
    }

    /**
     * 为 8 位用户代码加分隔符。
     *
     * @param string $code 规范化后的用户代码。
     * @return string
     */
    private function format_user_code( $code ) {
        $code = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $code ) );
        if ( ! is_string( $code ) || 8 !== strlen( $code ) ) {
            return (string) $code;
        }

        return substr( $code, 0, 4 ) . '-' . substr( $code, 4, 4 );
    }

    /**
     * 按用户代码查询设备授权记录。
     *
     * @param string $code 规范化后的 8 位用户代码。
     * @return object|null
     */
    private function get_device_row_by_code( $code ) {
        global $wpdb;

        $table = Yggdrasil_DB::oauth_devices_table();

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE user_code_hash = %s ORDER BY id DESC LIMIT 1",
                hash( 'sha256', (string) $code )
            )
        );
    }

    /**
     * 判断数据库行是否过期。
     *
     * @param object $row 含 expires 字段的记录。
     * @return bool
     */
    private function is_row_expired( $row ) {
        if ( ! is_object( $row ) || empty( $row->expires ) ) {
            return true;
        }

        $timestamp = strtotime( (string) $row->expires . ' UTC' );

        return false === $timestamp || $timestamp < time();
    }

    /**
     * 清理过期的授权代码与设备代码。
     */
    private function cleanup_expired() {
        global $wpdb;

        $threshold = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
        $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM ' . Yggdrasil_DB::oauth_codes_table() . ' WHERE expires < %s',
                $threshold
            )
        );
        $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM ' . Yggdrasil_DB::oauth_devices_table() . ' WHERE expires < %s',
                $threshold
            )
        );
    }

    // ---------- 有效期 ----------

    /**
     * 访问令牌有效期（秒）。
     *
     * @return int
     */
    private function get_access_token_ttl() {
        $ttl = class_exists( 'Yggdrasil_Settings' )
            ? (int) Yggdrasil_Settings::get_token_expiry_seconds()
            : (int) apply_filters( 'yggdrasil_token_expiry', 86400 );

        $ttl = (int) apply_filters( 'yggdrasil_oauth_access_token_ttl', $ttl );

        return $ttl > 0 ? $ttl : 86400;
    }

    /**
     * 刷新令牌有效期（秒）。
     *
     * @return int
     */
    private function get_refresh_token_ttl() {
        $ttl = (int) apply_filters( 'yggdrasil_oauth_refresh_token_ttl', self::REFRESH_TOKEN_TTL );

        return $ttl > 0 ? $ttl : self::REFRESH_TOKEN_TTL;
    }

    /**
     * 授权代码有效期（秒）。
     *
     * @return int
     */
    private function get_auth_code_ttl() {
        $ttl = (int) apply_filters( 'yggdrasil_oauth_authorization_code_ttl', self::AUTH_CODE_TTL );

        return $ttl > 0 ? $ttl : self::AUTH_CODE_TTL;
    }

    /**
     * 设备代码有效期（秒）。
     *
     * @return int
     */
    private function get_device_code_ttl() {
        $ttl = (int) apply_filters( 'yggdrasil_oauth_device_code_ttl', self::DEVICE_CODE_TTL );

        return $ttl > 0 ? $ttl : self::DEVICE_CODE_TTL;
    }

    // ---------- 签名密钥 ----------

    /**
     * 获取（必要时生成）ID 令牌签名密钥。
     *
     * @return array|WP_Error
     */
    private static function get_key_pair() {
        if ( is_array( self::$key_cache ) ) {
            return self::$key_cache;
        }

        if ( ! function_exists( 'openssl_pkey_new' ) || ! function_exists( 'openssl_sign' ) ) {
            return new WP_Error( 'server_error', 'PHP openssl extension is required.' );
        }

        $stored = get_option( self::OPTION_PRIVATE_KEY, '' );
        if ( is_string( $stored ) && '' !== $stored ) {
            $resource = openssl_pkey_get_private( $stored );
            if ( false !== $resource && null !== $resource ) {
                $pair = self::key_pair_from_private( $resource, $stored );
                if ( ! is_wp_error( $pair ) ) {
                    self::$key_cache = $pair;
                    return $pair;
                }
            }
        }

        $resource = openssl_pkey_new(
            [
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]
        );
        if ( false === $resource || null === $resource ) {
            return new WP_Error( 'server_error', 'Unable to generate OAuth signing key.' );
        }

        $pem = '';
        if ( ! openssl_pkey_export( $resource, $pem ) || '' === $pem ) {
            return new WP_Error( 'server_error', 'Unable to export OAuth signing key.' );
        }

        $pair = self::key_pair_from_private( $resource, $pem );
        if ( is_wp_error( $pair ) ) {
            return $pair;
        }

        update_option( self::OPTION_PRIVATE_KEY, $pem, false );
        self::$key_cache = $pair;

        return $pair;
    }

    /**
     * 从私钥资源提取公钥参数与 kid。
     *
     * @param resource|OpenSSLAsymmetricKey $resource 私钥资源。
     * @param string                        $pem      私钥 PEM。
     * @return array|WP_Error
     */
    private static function key_pair_from_private( $resource, $pem ) {
        $details = openssl_pkey_get_details( $resource );
        if ( ! is_array( $details ) || empty( $details['rsa']['n'] ) || empty( $details['rsa']['e'] ) ) {
            return new WP_Error( 'server_error', 'Invalid OAuth signing key.' );
        }

        $n   = self::base64url_encode( $details['rsa']['n'] );
        $e   = self::base64url_encode( $details['rsa']['e'] );
        $kid = 'ygg-' . substr( hash( 'sha256', $details['rsa']['n'] . $details['rsa']['e'] ), 0, 16 );

        return [
            'private' => $pem,
            'n'       => $n,
            'e'       => $e,
            'kid'     => $kid,
        ];
    }

    /**
     * 获取 JWK（公钥）。
     *
     * @return array|null
     */
    private static function get_jwk() {
        $key = self::get_key_pair();
        if ( is_wp_error( $key ) ) {
            return null;
        }

        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $key['kid'],
            'n'   => $key['n'],
            'e'   => $key['e'],
        ];
    }

    /**
     * 使用 RS256 签名 JWT。
     *
     * @param array $claims 载荷。
     * @return string 失败时返回空串。
     */
    private function sign_jwt( $claims ) {
        $key = self::get_key_pair();
        if ( is_wp_error( $key ) ) {
            return '';
        }

        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => $key['kid'],
        ];

        $header_json = wp_json_encode( $header );
        $claims_json = wp_json_encode( $claims );
        if ( false === $header_json || false === $claims_json ) {
            return '';
        }

        $signing_input = self::base64url_encode( $header_json ) . '.' . self::base64url_encode( $claims_json );
        $signature     = '';
        $signed        = openssl_sign( $signing_input, $signature, $key['private'], OPENSSL_ALGO_SHA256 );
        if ( ! $signed ) {
            return '';
        }

        return $signing_input . '.' . self::base64url_encode( $signature );
    }

    /**
     * base64url 编码。
     *
     * @param string $data 原始数据。
     * @return string
     */
    private static function base64url_encode( $data ) {
        return rtrim( strtr( base64_encode( (string) $data ), '+/', '-_' ), '=' );
    }

    // ---------- 请求辅助 ----------

    /**
     * 读取请求参数（表单、JSON 与查询参数）。
     *
     * @param WP_REST_Request $request 请求对象。
     * @return array
     */
    private function get_request_params( $request ) {
        $params = [];

        if ( is_object( $request ) ) {
            if ( method_exists( $request, 'get_query_params' ) ) {
                $query = $request->get_query_params();
                if ( is_array( $query ) ) {
                    $params = array_merge( $params, $query );
                }
            }
            if ( method_exists( $request, 'get_body_params' ) ) {
                $body = $request->get_body_params();
                if ( is_array( $body ) ) {
                    $params = array_merge( $params, $body );
                }
            }
            if ( method_exists( $request, 'get_json_params' ) ) {
                $json = $request->get_json_params();
                if ( is_array( $json ) ) {
                    $params = array_merge( $params, $json );
                }
            }
        }

        if ( empty( $params ) && ! empty( $_POST ) && is_array( $_POST ) ) {
            $params = wp_unslash( $_POST );
        }

        return is_array( $params ) ? $params : [];
    }

    /**
     * 读取字符串参数。
     *
     * @param array  $params 参数数组。
     * @param string $key    键。
     * @return string
     */
    private function get_string_param( $params, $key ) {
        if ( ! isset( $params[ $key ] ) || ! is_string( $params[ $key ] ) ) {
            return '';
        }

        return trim( $params[ $key ] );
    }

    /**
     * 从 Authorization 头部读取 Bearer 令牌。
     *
     * @param WP_REST_Request $request 请求对象。
     * @return string
     */
    private function get_bearer_token( $request ) {
        $header = '';

        if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
            $header = (string) $request->get_header( 'authorization' );
        }

        if ( '' === $header ) {
            foreach ( [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ] as $key ) {
                if ( ! empty( $_SERVER[ $key ] ) ) {
                    $header = (string) $_SERVER[ $key ];
                    break;
                }
            }
        }

        if ( '' === $header && function_exists( 'getallheaders' ) ) {
            $headers = getallheaders();
            if ( is_array( $headers ) ) {
                foreach ( $headers as $name => $value ) {
                    if ( 'authorization' === strtolower( (string) $name ) ) {
                        $header = (string) $value;
                        break;
                    }
                }
            }
        }

        if ( preg_match( '/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches ) ) {
            return $matches[1];
        }

        return '';
    }

    /**
     * OAuth 错误响应。
     *
     * @param string $code    错误类型。
     * @param string $message 错误描述。
     * @param int    $status  状态码。
     * @return WP_REST_Response
     */
    private function error_response( $code, $message, $status = 400 ) {
        $response = new WP_REST_Response(
            [
                'error'             => (string) $code,
                'error_description' => (string) $message,
            ],
            (int) $status
        );
        $response->header( 'Cache-Control', 'no-store' );
        $response->header( 'Pragma', 'no-cache' );

        return $response;
    }

    /**
     * 清理用户相关的 OAuth 数据（用户被删除时调用）。
     *
     * @param int $user_id 用户 ID。
     */
    public static function delete_user_data( $user_id ) {
        global $wpdb;

        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) {
            return;
        }

        $wpdb->delete( Yggdrasil_DB::oauth_codes_table(), [ 'user_id' => $user_id ], [ '%d' ] );
        $wpdb->delete( Yggdrasil_DB::oauth_devices_table(), [ 'user_id' => $user_id ], [ '%d' ] );
    }
}
