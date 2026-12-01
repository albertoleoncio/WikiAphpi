<?php
require_once 'interface.php';
require_once 'exception.php';
require_once 'see.php';
require_once 'do.php';
require_once 'behalf.php';
require_once 'mock.php';

/**
 * Represents a class that implements the WikiAphpiInterface and provides functionality
 * for making requests to a MediaWiki API while being logged out.
 * @see see.php
 * @uses WikiAphpiSee
 */
class WikiAphpiUnlogged implements WikiAphpiInterface
{
    use WikiAphpiSee;

    /** @var string The base URL for API requests. */
    private $endpoint;

    /**
     * Constructor for WikiAphpi class with login.
     *
     * @param string $endpoint The base URL for API requests.
     * @param string $userAPI The username to use for API requests.
     * @param string $passAPI The password to use for API requests.
     */
    public function __construct($endpoint)
    {
        $this->endpoint = $endpoint;
    }

    /**
     * Sends a curl request to the specified endpoint with the provided parameters.
     *
     * @param string $endpoint The endpoint to send the request to.
     * @param array $params The parameters to include in the request.
     * @param bool $isPost Whether the request should be a POST request (true) or a GET request (false).
     * @return array The response from the curl request.
     * @throws Exception if there is an error sending the curl request.
     */
    public function performRequest(array $params, bool $isPost, array $headers = []): array
    {
        $url = $this->endpoint;
        $ch = curl_init();

        // making sure to request the right format
        $params['format'] = 'json';

        // assert user is logged out
        $params['assert'] = 'anon';

        // set the request type and parameters
        if ($isPost) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        } else {
            $url .= "?" . http_build_query($params);
        }

        // optional for specific headers
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        // set other curl options as needed
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        // add user agent to avoid 403 errors
        curl_setopt($ch, CURLOPT_USERAGENT, 'WikiAphpi/1.0 (https://github.com/albertoleoncio/WikiAphpi)');

        // execute the curl request and handle any errors
        $result = curl_exec($ch);
        if ($result === false) {
            throw new ContentRetrievalException(curl_error($ch));
        }

        // close the curl handle and return the result
        $result2 = @json_decode($result, true);
        if ($result2 === null) {
            throw new InvalidArgumentException("Error decoding JSON. API' format is JSON?");
        }

        return $result2;
    }
}

/**
 * Represents a class that implements the WikiAphpiInterface and provides functionality
 * for making requests to a MediaWiki API while being logged in.
 * @see see.php
 * @see do.php
 * @uses WikiAphpiSee
 * @uses WikiAphpiDo
 */
class WikiAphpiLogged implements WikiAphpiInterface
{
	use WikiAphpiDo;

	/** @var string The base URL for API requests. */
    private $endpoint;

    /** @var resource The cURL handle that keeps this client's cookies in memory. */
    private $curlHandle;

    /** @var string The username to use for API requests. */
    private $userAPI;

    /** @var string The password to use for API requests. */
    private $passAPI;
	
    /**
     * Constructor for WikiAphpi class with login.
     *
     * @param string $endpoint The base URL for API requests.
     * @param string $userAPI The username to use for API requests.
     * @param string $passAPI The password to use for API requests.
     */
    public function __construct($endpoint, $userAPI, $passAPI)
    {
        $this->endpoint = $endpoint;
        $this->userAPI = $userAPI;
        $this->passAPI = $passAPI;

        // perform login in constructor
        $this->login();
    }

	/**
     * Sends a curl request to the specified endpoint with the provided parameters.
     *
     * @param string $endpoint The endpoint to send the request to.
     * @param array $params The parameters to include in the request.
     * @param bool $isPost Whether the request should be a POST request (true) or a GET request (false).
     * @return array The response from the curl request.
     * @throws Exception if there is an error sending the curl request.
     */
    public function performRequest(array $params, bool $isPost, array $headers = []): array
    {
        return $this->performRequestWithRetry($params, $isPost, $headers, true);
    }

    /**
     * Sends a request and optionally retries it after reauthenticating.
     *
     * @param array $params The parameters to include in the request.
     * @param bool $isPost Whether the request should be a POST request.
     * @param array $headers Optional request headers.
     * @param bool $retryOnAuthFailure Whether to reauthenticate once on assertuserfailed.
     * @return array The response from the API.
     */
    private function performRequestWithRetry(array $params, bool $isPost, array $headers, bool $retryOnAuthFailure): array
    {
        $url = $this->endpoint;
        if ($this->curlHandle === null) {
            $this->curlHandle = curl_init();
            curl_setopt($this->curlHandle, CURLOPT_COOKIEFILE, '');
        }
        $ch = $this->curlHandle;

        // making sure to request the right format
        $params['format'] = 'json';

        // assert user is logged in
        $isLoginRequest =
            ($params['action'] ?? null) === 'login' ||
            ($params['type'] ?? null) === 'login';

        if (!$isLoginRequest) {
            $params['assert'] = 'user';
            $params['assertuser'] = strtok($this->userAPI, '@');
        }

        // set the request type and parameters
        if ($isPost) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, null);
            curl_setopt($ch, CURLOPT_HTTPGET, true);
            $url .= "?" . http_build_query($params);
        }

        // set other curl options as needed
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        // execute the curl request and handle any errors
        $result = curl_exec($ch);
        if ($result === false) {
            throw new ContentRetrievalException(curl_error($ch));
        }

        // Keep the handle open so subsequent requests use the same in-memory cookies.
        $result2 = @json_decode($result, true);
        if ($result2 === null) {
            throw new InvalidArgumentException("Error decoding JSON. API' format is JSON?");
        }

        if (
            $retryOnAuthFailure &&
            !$isLoginRequest &&
            ($result2['error']['code'] ?? null) === 'assertuserfailed'
        ) {
            $this->resetSession();
            $this->login();
            return $this->performRequestWithRetry($params, $isPost, $headers, false);
        }

        return $result2;
    }

    /**
     * Discards the current cURL handle and its in-memory cookies.
     */
    private function resetSession()
    {
        if ($this->curlHandle !== null) {
            curl_close($this->curlHandle);
            $this->curlHandle = null;
        }
    }


    /**
     * Logs in to the API using the provided username and password.
     *
     * @return string The username of the logged-in user.
     */
    private function login()
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            //Verifica maxlag e coleta token para login
            $token_params = [
                "action"    => "query",
                "meta"      => "tokens",
                "type"      => "login",
                "format"    => "json",
                "maxlag"    => "5"
            ];
            $token_api = $this->performRequest($token_params, false);
            $token = $token_api["query"]["tokens"]["logintoken"] ?? false;

            //Interrompe script caso ocorra erro na obtenção do token de login
            if ($token === false) {
                throw new ContentRetrievalException($token_api);
            }

            //Executa login
            $login_params = [
                "action"        => "login",
                "lgname"        => $this->userAPI,
                "lgpassword"    => $this->passAPI,
                "lgtoken"       => $token,
                "format"        => "json"
            ];
            $login_api = $this->performRequest($login_params, true);
            $logged_username = $login_api["login"]["lgusername"] ?? false;

            if ($logged_username !== false) {
                return $logged_username;
            }

            $reason = $login_api["login"]["reason"] ?? '';
            if (
                $attempt === 0 &&
                is_string($reason) &&
                strpos($reason, 'Unable to continue login. Your session most likely timed out.') !== false
            ) {
                $this->resetSession();
                continue;
            }

            //Interrompe script caso login não tenha ocorrido
            throw new ContentRetrievalException($login_api);
        }
    }
}

/**
 * Represents a class that implements the WikiAphpiInterface and mocks the functionality
 * for making requests to a MediaWiki API.
 */
class WikiAphpiTest implements WikiAphpiInterface
{
    use WikiAphpiMock;

    /**
     * Constructor for WikiAphpi class with login.
     *
     * @param string $endpoint The base URL for API requests.
     * @param string $userAPI The username to use for API requests.
     * @param string $passAPI The password to use for API requests.
     */
    public function __construct($endpoint, $userAPI, $passAPI)
    {
        $this->endpoint = $endpoint;
    }
	
	/**
     * Sends a curl request to the specified endpoint with the provided parameters.
     *
     * @param string $endpoint The endpoint to send the request to.
     * @param array $params The parameters to include in the request.
     * @param bool $isPost Whether the request should be a POST request (true) or a GET request (false).
     * @return array The response from the curl request.
     * @throws Exception if there is an error sending the curl request.
     */
    public function performRequest(array $params, bool $isPost, array $headers = []): array
    {
        $url = $this->endpoint;
        $ch = curl_init();

        // making sure to request the right format
        $params['format'] = 'json';

        // set the request type and parameters
        if ($isPost) {
            return [];
        } else {
            $url .= "?" . http_build_query($params);
        }

        // optional for specific headers
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        // set other curl options as needed
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        // execute the curl request and handle any errors
        $result = curl_exec($ch);
        if ($result === false) {
            throw new ContentRetrievalException(curl_error($ch));
        }

        // close the curl handle and return the result
        $result2 = @json_decode($result, true);
        if ($result2 === null) {
            throw new InvalidArgumentException("Error decoding JSON. API' format is JSON?");
        }

        return $result2;
    }
}

/**
 * Represents a class that implements the WikiAphpiInterface and provides functionality
 * for making requests to a MediaWiki API with OAuth authentication.
 *
 * @see see.php
 * @see do.php
 * @uses WikiAphpiSee
 * @uses WikiAphpiDo
 * @uses WikiAphpiBehalf
 */
class WikiAphpiOAuth implements WikiAphpiInterface
{
    use WikiAphpiBehalf;

    /** @var string The base URL for API requests. */
    private $endpoint;

    /** @var string The base URL for OAuth requests. */
    private $endpointOAuth;

    /** @var string The consumer key for OAuth authentication. */
    private $consumerKey;

    /** @var string The secret key for OAuth authentication. */
    private $consumerSecret;

    /** @var string The session key for OAuth authentication. */
    private $sessionKey;

    /** @var string The session secret for OAuth authentication. */
    private $sessionSecret;
    
    /**
     * Constructor for the WikiAphpiOAuth class with setup.
     *
     * Initializes a new instance of the WikiAphpiOAuth class and sets the endpoint, consumer key, and consumer secret.
     * Additionally, it sets the OAuth endpoint for OAuth requests and performs setup to set up the session cookie and
     * fetch access tokens if this is the callback from requesting authorization.
     *
     * @param string $endpoint      The base URL for API requests.
     * @param string $consumerKey   The consumer key to use for API requests.
     * @param string $consumerSecret The secret key to use for API requests.
     */
    public function __construct($endpoint, $consumerKey, $consumerSecret)
    {
        $this->endpoint = $endpoint;
        $this->consumerKey = $consumerKey;
        $this->consumerSecret = $consumerSecret;
        $this->endpointOAuth = 'https://meta.wikimedia.org/w/index.php';

        // perform setup in constructor
        $this->setup();
    }

    /**
     * Sends a cURL request to the specified endpoint with the provided parameters.
     *
     * This method sends a cURL request to the specified endpoint with the provided parameters and returns the response
     * in JSON format. It prepares headers, sets the request type and parameters, and handles any errors that occur during
     * the cURL request. Additionally, it decodes the result from JSON format if possible.
     *
     * @param array $params   The parameters for the API request.
     * @param bool  $isPost   A boolean indicating whether the request is a POST request.
     * @param bool  $headers  A boolean indicating whether headers are needed in the cURL request.
     *
     * @return array The response from the API request in PHP format.
     *
     * @throws ContentRetrievalException If there is an error during the cURL request.
     * @throws InvalidArgumentException If the API response cannot be decoded from JSON format.
     */
    public function performRequest(array $params, bool $isPost, array $headers = []): array
    {
        $url = $this->endpoint;
        $ch = curl_init();

        // making sure to request the right format
        $params['format'] = 'json';

        // prepare headers
        $oauthHeaders = array(
            'oauth_consumer_key'     => $this->consumerKey,
            'oauth_token'            => $_SESSION['sessionKey'] ?? '',
            'oauth_version'          => '1.0',
            'oauth_nonce'            => bin2hex(random_bytes(16)),
            'oauth_timestamp'        => time(),
            'oauth_signature_method' => 'HMAC-SHA1',
        );
        if (!empty($headers)) $oauthHeaders += $headers;

        $signature = $this->signRequest(
            $isPost ? 'POST' : 'GET', 
            $url,
            $params + $oauthHeaders 
        );
        $oauthHeaders['oauth_signature'] = $signature;
        $authHeader = array();
        foreach ( $oauthHeaders as $k => $v ) {
            $authHeader[] = rawurlencode( $k ) . '="' . rawurlencode( $v ) . '"';
        }
        $authHeader = 'Authorization: OAuth ' . join( ', ', $authHeader );

        // set the request type and parameters
        if ($isPost) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        } else {
            $url .= "?" . http_build_query($params);
        }

        // set other curl options as needed
        curl_setopt($ch, CURLOPT_HTTPHEADER, [$authHeader]);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        // execute the curl request and handle any errors
        $result = curl_exec($ch);
        if ($result === false) {
            throw new ContentRetrievalException(curl_error($ch));
        }

        // close the curl handle and return the result
        $decodedResult = json_decode($result, true);
        if ($decodedResult === null) {
            throw new InvalidArgumentException("Error decoding JSON. API' format is JSON?");
        }

        return $decodedResult;
    }

    /**
     * Sets up the session cookie and fetches access tokens if this is the callback from requesting authorization.
     *
     * This method sets up the session cookie with the appropriate parameters. It loads the user token (request or access)
     * from the session and fetches the access token if this is the callback from requesting authorization.
     */
    public function setup()
    {
        // Setup the session cookie
        session_name( str_replace('.php', '', $_SERVER['SCRIPT_NAME']) );
        $params = session_get_cookie_params();
        session_set_cookie_params(
            $params['lifetime'],
            dirname( $_SERVER['SCRIPT_NAME'] )
        );

        // Load the user token (request or access) from the session
        session_start();
        $this->sessionKey = '';
        $this->sessionSecret = '';
        if ( isset( $_SESSION['sessionKey'] ) ) {
            $this->sessionKey = $_SESSION['sessionKey'];
            $this->sessionSecret = $_SESSION['sessionSecret'];
        }
        session_write_close();

        // Fetch the access token if this is the callback from requesting authorization
        if ( isset( $_GET['oauth_verifier'] ) && $_GET['oauth_verifier'] ) {
            $this->gotLogin();
        } elseif ( isset( $_GET['oauth'] ) && $_GET['oauth'] === 'seek' ){
            $this->seekLogin();
        }
    }
}