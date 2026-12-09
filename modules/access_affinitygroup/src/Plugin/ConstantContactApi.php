<?php

namespace Drupal\access_affinitygroup\Plugin;

use Drupal\access_affinitygroup\CcLogic;

/**
 * Make Constant Contact api call.
 */
class ConstantContactApi {

  /**
   * Return constantcontact.settings config.
   */
  private $configSettings;

  /**
   * Return access_token.
   */
  private $accessToken;

  /**
   * Return refresh_token.
   */
  private $refreshToken;

  /**
   * Return environment.
   */
  private $environment;

  /**
   * Return clientId.
   */
  private $clientId;

  /**
   * Return clientSecret.
   */
  private $clientSecret;

  private $httpResponseCode;
  private $errorMessage;
  /**
   * If true, log but do not display err to user.
   */
  private $supressErrDisplay;

  /**
   * Return cc key.
   */
  private $cc_key;

  /**
   * Return key secret.
   */
  private $key_secret;

  /**
   * Function to sort the curl headers.
   * Sets the clientId and the clientSecret. If they are not present, sets to empty.
   */
  public function __construct($env = NULL) {
    try {
      if ($env) {
        $this->environment = $env;
      } else {
        $this->getEnvironment();
      }

      $this->accessToken = $this->getAppToken();
      $this->refreshToken = $this->getRefreshToken();
      $this->getKey();

      $cc_key = $this->cc_key;
      if (empty($cc_key)) {
        \Drupal::logger('access_affinitygroup')->error('Constant Contact: client id not in repository.');
      }
      $this->clientId = $cc_key;

      $key_secret = $this->key_secret;
      if (empty($key_secret)) {
        \Drupal::logger('access_affinitygroup')->error('Constant Contact: client secret not in repository.');
      }

      $this->clientSecret = $key_secret;
      $this->supressErrDisplay = FALSE;

      if (empty($this->clientSecret) || empty($this->clientId)) {
        if (CcLogic::isLiveEnv(getenv('PANTHEON_ENVIRONMENT') ?: NULL)) {
          $policy = 'affinitygroup';
          $policy_subtype = 'cc_error';
          $role = 'site_developer';
          $site_dev_emails = \Drupal::service('access_misc.usertools')->getEmails([$role], []);
          if (!empty($site_dev_emails)) {
            $message = t('Constant Contact: client id or secret not set.');
            $variables = [
              'message' => $message,
            ];

            \Drupal::service('access_misc.symfony.mail')->email($policy, $policy_subtype, $site_dev_emails, $variables);
          }
        }
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('access_affinitygroup')->notice('Exception in constantContactApi constructor: ' . $e->getMessage());

      if (CcLogic::isLiveEnv(getenv('PANTHEON_ENVIRONMENT') ?: NULL)) {
        $policy = 'affinitygroup';
        $policy_subtype = 'cc_error';
        $role = 'site_developer';
        $site_dev_emails = \Drupal::service('access_misc.usertools')->getEmails([$role], []);

        if (!empty($site_dev_emails)) {
          $message = t('Exception in constantContactApi constructor: ') . $e->getMessage();
          $variables = [
            'message' => $message,
          ];
          \Drupal::service('access_misc.symfony.mail')->email($policy, $policy_subtype, $site_dev_emails, $variables);
        }
      }
    }
  }

  /**
   *
   */
  public function setSupressErrDisplay($v) {
    $this->supressErrDisplay = $v;
  }

  /**
   * Whether API error display to the messenger is currently suppressed.
   *
   * @return bool
   *   TRUE if error display is suppressed.
   */
  public function getSupressErrDisplay() {
    return (bool) $this->supressErrDisplay;
  }

  /**
   * The Constant Contact error message from the most recent apiCall().
   *
   * @return string|null
   *   The error message, or NULL if the last call had none.
   */
  public function getErrorMessage() {
    return $this->errorMessage;
  }

  /**
   * The HTTP status code from the most recent apiCall().
   */
  public function getHttpResponseCode() {
    return $this->httpResponseCode;
  }

  /**
   * @param  $redirectURI
   *   - URL Encoded Redirect URI
   * @param  $scope
   *   - URL encoded, plus sign delimited list of scopes that your
   *   application requires. The 'offline_access' scope needed to request a
   *   refresh token is added by default.
   * @param  $state
   *   - Arbitrary string value(s) to verify response and preserve
   *   application state
   * @return string - Full Authorization URL
   */
  public function getAuthorizationURL($redirectURI, $scope, $state) {
    // Create authorization URL.
    $baseURL = "https://authz.constantcontact.com/oauth2/default/v1/authorize";
    $authURL = $baseURL . "?client_id=" . $this->cc_key . "&scope=" . $scope . "+offline_access&response_type=code&state=" . $state . "&redirect_uri=" . $redirectURI;

    return $authURL;
  }

  /**
   * Get the Constant Contact key and secret.
   */
  private function getKey() {
    $key_entity = \Drupal::service('key.repository')->getKey('constant_contact_json');

    if (!$key_entity) {
      \Drupal::logger('access_affinitygroup')->warning('Constant Contact key "constant_contact_json" not found.');
      $this->cc_key = '';
      $this->key_secret = '';
      return;
    }

    $keys = $key_entity->getKeyValues();
    $env = $this->environment;

    // Check if $keys is an array with elements, or handle as a string.
    if (is_array($keys) && !empty($keys)) {
      $key_value = $keys[0];
    } elseif (is_string($keys)) {
      $key_value = $keys;
    } else {
      \Drupal::logger('access_affinitygroup')->warning('Constant Contact key values are empty or invalid.');
      $this->cc_key = '';
      $this->key_secret = '';
      return;
    }

    $decoded = json_decode($key_value, true);
    $cc_key = isset($decoded[$env]['id']) ? $decoded[$env]['id'] : null;
    $key_secret = isset($decoded[$env]['secret']) ? $decoded[$env]['secret'] : null;

    $this->cc_key = $cc_key ? urlencode(trim($cc_key)) : '';
    $this->key_secret = $key_secret ? urlencode(trim($key_secret)) : '';
  }

  /**
   * Get the current environment.
   */
  public function getEnvironment() {
    $pantheonEnv = getenv('PANTHEON_ENVIRONMENT');
    $forced = \Drupal::state()->get('access_affinitygroup.forcedTokenSettings');
    $domainClass = \Drupal::service('access_misc.sitetools')->getDomain();

    $env = CcLogic::resolveCcEnvironment(
      $pantheonEnv === FALSE ? NULL : $pantheonEnv,
      $domainClass,
      $forced ?: NULL
    );

    $this->environment = $env;

    return $env;
  }

  /**
   * The environment this client was built for.
   *
   * Unlike getEnvironment(), this keeps an environment that was passed to the
   * constructor instead of resolving it again from the current domain.
   */
  public function currentEnvironment() {
    return $this->environment ?: $this->getEnvironment();
  }

  /**
   * Get the email.
   */
  public function getEmail() {
    $env = $this->environment;
    $email = [
      'test' => 'andrew+dev@elytra.net',
      'support' => 'supportapiaccess@access-ci.org',
      'openondemand' => 'info@openondemand.org',
    ];

    return $email[$env];
  }

  /**
   * Get the from name.
   */
  public function getFromName() {
    $env = $this->environment;
    $from = [
      'test' => 'Test Account',
      'support' => 'ACCESS Support',
      'openondemand' => 'Open OnDemand Community Hub',
    ];

    return $from[$env];
  }

  /**
   * Get the user CC id.
   */
  public function getUserCcId($user_cc_json) {
    $env = $this->environment;
    $user_cc_json = json_decode($user_cc_json, TRUE);
    return $user_cc_json[$env] ?? 0;
  }

  /**
   * Initialize Constant Contact Token.
   */
  public function initializeToken($code) {
    try {
      $clientId = $this->clientId;
      $clientSecret = $this->clientSecret;
      $host = \Drupal::request()->getSchemeAndHttpHost();
      $redirectURI = urlencode("$host/admin/services/constantcontact-token");

      $returned_token = $this->getAccessToken($redirectURI, $clientId, $clientSecret, $code);
      $returned_token = json_decode($returned_token);

      if (isset($returned_token->error)) {
        \Drupal::logger('access_affinitygroup')->notice("cc init token err set: " . $returned_token->error_description);
      }

      if ($returned_token && !isset($returned_token->error)) {
        $this->setAccessToken($returned_token->access_token);
        $this->setRefreshToken($returned_token->refresh_token);
        \Drupal::logger('access_affinitygroup')->notice("Constant Contact: new access_token and refresh_token stored");
        \Drupal::messenger()->addMessage("Constant Contact: new access_token and refresh_token stored");
      }
      else {
        $this->apiError($returned_token->error, $returned_token->error_description);
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('access_affinitygroup')->notice("cc init token exception: " . $e->getMessage());
    }
  }

  /**
   * Refresh Constant Contact Token and set new ones.
   */
  public function newToken() {
    $env = $this->environment;
    // Capture the refresh token from a FRESH read before contending for the
    // lock. Use getRefreshToken() (the per-env string) rather than
    // $this->refreshToken, whose format historically differed between get/set.
    // The same value is compared in shouldSkipRefresh() AND sent in the POST
    // body, so the comparison operand and the refresh payload are identical.
    $usedRefresh = $this->getRefreshToken();
    $lockName = 'access_affinitygroup.cc_token_refresh.' . $env;
    $lock = \Drupal::lock();

    // Fail-closed acquire. A caller may only rotate while holding the lock; the
    // 60s lifetime is the stale-lock self-heal (DatabaseLockBackend has no
    // lock-age API) — a crashed holder cannot block sends for over a minute.
    $haveLock = $lock->acquire($lockName, 60);
    if (!$haveLock) {
      // Holder is mid-refresh. If they already rotated, adopt and go (no wait).
      if (CcLogic::shouldSkipRefresh($usedRefresh, $this->getRefreshToken())) {
        $this->accessToken = $this->getAppToken();
        \Drupal::logger('access_affinitygroup')->notice(
          'CC token already refreshed by another process for env @env; skipping redundant refresh.',
          ['@env' => $env]
        );
        return;
      }
      // Wait once for the holder to finish, then try to take the lock.
      $lock->wait($lockName, 5);
      $haveLock = $lock->acquire($lockName, 60);
      if (!$haveLock) {
        // Still contended. Do NOT rotate without the lock — a second concurrent
        // rotation would invalidate the other process's freshly-stored token.
        // Fall through to the caller's honest-failure path instead.
        \Drupal::logger('access_affinitygroup')->warning(
          'CC token refresh contended for env @env; another process holds the refresh lock, not refreshing this call.',
          ['@env' => $env]
        );
        return;
      }
    }

    try {
      // We hold the lock. Re-read: a changed refresh token means another
      // process rotated while we waited. It is written AFTER the access token
      // in the success path below, so a changed refresh token guarantees the
      // new access token is already stored — adopt it and skip a redundant
      // rotation. The finally below releases the lock on this return too.
      if (CcLogic::shouldSkipRefresh($usedRefresh, $this->getRefreshToken())) {
        $this->accessToken = $this->getAppToken();
        \Drupal::logger('access_affinitygroup')->notice(
          'CC token already refreshed by another process for env @env; skipping redundant refresh.',
          ['@env' => $env]
        );
        return;
      }

      $clientId = $this->clientId;
      $clientSecret = $this->clientSecret;
      // Use cURL to get a new access token and refresh token.
      $ch = curl_init();

      // Define base URL.
      $base = 'https://authz.constantcontact.com/oauth2/default/v1/token';

      // Send the refresh token in the POST body, not the URL query string —
      // query strings are logged by web servers, proxies, and CDNs far more
      // readily than POST bodies. http_build_query() also url-encodes the
      // token, which the old string concatenation never did.
      curl_setopt($ch, CURLOPT_URL, $base);
      curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'refresh_token' => $usedRefresh,
        'grant_type' => 'refresh_token',
      ]));

      // Set authorization header
      // Make string of "API_KEY:SECRET".
      $auth = $clientId . ':' . $clientSecret;
      // Base64 encode it.
      $credentials = base64_encode($auth);
      // Create and set the Authorization header to use the encoded credentials,
      // and set the Content-Type header.
      $authorization = 'Authorization: Basic ' . $credentials;
      curl_setopt($ch, CURLOPT_HTTPHEADER, [$authorization, 'Content-Type: application/x-www-form-urlencoded']);

      // Set method and to expect response.
      curl_setopt($ch, CURLOPT_POST, TRUE);
      curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);

      // Make the call.
      $result = curl_exec($ch);
      $result = json_decode($result);

      $httpCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
      curl_close($ch);

      if (!isset($result->error)) {
        // Write-ordering invariant: access token BEFORE refresh token, so a
        // changed refresh token in state guarantees the new access token is
        // already stored (the skip path above relies on this). Do not reorder.
        $this->setAccessToken($result->access_token);
        $this->setRefreshToken($result->refresh_token);
        \Drupal::logger('access_affinitygroup')->notice("Constant Contact: new access_token and refresh_token stored $env");
        \Drupal::messenger()->addMessage("Constant Contact: new access_token and refresh_token stored");
      }
      else {
        \Drupal::logger('access_affinitygroup')->notice("Token httpCode: $httpCode");
        \Drupal::logger('access_affinitygroup')->error("Token Error: env $env");
        $this->apiError($result->error, $result->error_description);

        if (CcLogic::isLiveEnv(getenv('PANTHEON_ENVIRONMENT') ?: NULL)) {
          $policy = 'affinitygroup';
          $policy_subtype = 'cc_error';
          $role = 'site_developer';
          $site_dev_emails = \Drupal::service('access_misc.usertools')->getEmails([$role], []);

          if (!empty($site_dev_emails)) {
            $host = \Drupal::request()->getSchemeAndHttpHost();
            $message = 'New token error at host ' . $host . '. See logs for access_affinitygroup.';
            $variables = [
              'message' => $message,
            ];
            \Drupal::service('access_misc.symfony.mail')->email($policy, $policy_subtype, $site_dev_emails, $variables);
          }
        }
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('access_affinitygroup')->notice('Exception in new token: ' . $e->getMessage());
    }
    finally {
      // Release on every exit path (success, CC error, exception).
      $lock->release($lockName);
    }
  }

  /**
   * @param $key
   *   - error key.
   * @param $message
   *   - error message.
   */
  public function apiError($key, $message) {

    \Drupal::logger('access_affinitygroup')->error("$key: $message");
    if (!$this->supressErrDisplay) {
      \Drupal::messenger()->addMessage("$key: $message", 'error');
    }
  }

  /**
   * Make api call with retry logic for rate limiting.
   *
   * @param $endpoint
   *   - end of the URL api call.
   * @param $post_data
   *   - included with $type PUT json encoded.
   * @param $type
   *   - POST or GET, defaults to GET.
   * @param $retryCount
   *   - Internal: current retry attempt (used for recursion).
   *
   *   Returns result from CC call or NULL upon error.
   *   If error returned from Constant contact:
   *   this function will show the http error
   *   as well and any error message from constant contact.
   *   this->httpResponseCode set
   *   this->errorMessage set to CC error message as well.
   */
  public function apiCall($endpoint, $post_data = NULL, $type = 'GET', $retryCount = 0) {
    $maxRetries = 3;

    // Reset so a stale message from a previous call cannot leak.
    $this->errorMessage = NULL;

    $access_token = $this->accessToken;
    // Use cURL to get a new access token and refresh token.
    $ch = curl_init();

    // Create full request URL.
    $url = 'https://api.cc.email/v3' . $endpoint;
    curl_setopt($ch, CURLOPT_URL, $url);

    // Set authorization header
    // Make string of "API_KEY".
    $auth = $access_token;
    // Base64 encode it.
    $credentials = $auth;
    // Create and set the Authorization header to use the encoded credentials,
    // and set the Content-Type header.
    $authorization = 'Authorization: Bearer ' . $credentials;
    curl_setopt($ch, CURLOPT_HTTPHEADER, [$authorization, 'Content-Type: application/json']);

    if ($type != 'GET') {

      curl_setopt($ch, CURLOPT_POSTFIELDS, $post_data);

      if ($type == 'POST') {
        curl_setopt($ch, CURLOPT_POST, TRUE);
      }
      elseif ($type == 'PUT') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
      }
      elseif ($type == 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "DELETE");
      }
    }

    // Set method and to expect response.
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);

    // Make the call.
    $returned_result = curl_exec($ch);
    $result = json_decode($returned_result);

    // Log any http error code.
    $this->httpResponseCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    // Handle retryable errors with exponential backoff.
    // 429 = Too Many Requests (rate limit)
    // 500 = Internal Server Error (transient)
    // 504 = Gateway Timeout (transient)
    $retryableCodes = [429, 500, 504];
    if (in_array($this->httpResponseCode, $retryableCodes) && $retryCount < $maxRetries) {
      // Exponential backoff: 1s, 2s, 4s.
      $waitSeconds = pow(2, $retryCount);
      \Drupal::logger('access_affinitygroup')->notice(
        'Constant Contact API error (@code). Waiting @seconds seconds before retry @retry of @max.',
        ['@code' => $this->httpResponseCode, '@seconds' => $waitSeconds, '@retry' => $retryCount + 1, '@max' => $maxRetries]
      );
      sleep($waitSeconds);
      return $this->apiCall($endpoint, $post_data, $type, $retryCount + 1);
    }

    // A 401 means the access token expired. Refresh once using the stored
    // refresh token, then retry the original call a single time. Guard with
    // $retryCount so a persistently-bad token cannot loop.
    //
    // LIVE ONLY (CcLogic::isLiveEnv): refreshing rotates the shared refresh
    // token and would invalidate live's tokens if done from a non-live env
    // (same root-cause guard as the cron refresh in access_affinitygroup_cron).
    // On non-live a 401 falls through to the normal error path and surfaces the
    // honest failure message rather than silently rotating a live token slot.
    // NOTE: this guards on the Pantheon env, not the resolved CC env — so when
    // the forced-override escape hatch points a multidev at a live account, a
    // 401 there will NOT auto-refresh. That is intentional (see the testing
    // section): only live may rotate live tokens.
    $pantheonEnv = getenv('PANTHEON_ENVIRONMENT');
    if ($this->httpResponseCode == 401 && $retryCount < 1 && CcLogic::isLiveEnv($pantheonEnv === FALSE ? NULL : $pantheonEnv)) {
      \Drupal::logger('access_affinitygroup')->notice(
        'Constant Contact 401 on @endpoint; attempting token refresh and one retry.',
        ['@endpoint' => $endpoint]
      );
      // Suppress raw CC error display during the refresh so a failed refresh
      // does not dump a technical error on top of the caller's user-facing
      // message (e.g. the honest "could not confirm" send message). Restore
      // the prior setting afterward.
      $prevSupress = $this->supressErrDisplay;
      $this->setSupressErrDisplay(TRUE);
      $this->newToken();
      $this->setSupressErrDisplay($prevSupress);
      // newToken() persists and sets $this->accessToken on success; pick it up.
      $this->accessToken = $this->getAppToken();
      return $this->apiCall($endpoint, $post_data, $type, $retryCount + 1);
    }

    // Skip error logging for 409 Conflict — callers like addContact() handle
    // this by extracting the existing contact ID from the error response.
    if ($this->httpResponseCode != 409) {
      $errMsg = getHttpErrMsg($this->httpResponseCode);
      if (!empty($errMsg)) {
        $this->apiError($errMsg, "");
      }
      elseif (!CcLogic::httpSucceeded($this->httpResponseCode) && empty($returned_result)) {
        // Non-2xx with no body: a genuine failure with no parseable detail.
        $this->apiError("Error from Constant Contact: no result", "");
        return NULL;
      }
    }

    // Check for CC error. error_key field is only present in case of error.
    // First special case: when unauth (ie token not refreshed) returned_result is not
    // an array list like rest of error returns.
    if (preg_match('/error_key/', $returned_result, $matches, PREG_OFFSET_CAPTURE)) {

      if (![] === $result) {
        $errmsg = $result->error_message;
        $errkey = $result->error_key;
      }
      else {
        foreach ($result as $error) {
          if (empty($error)) {
            $errmsg = "Unknown ConstantContact Error.";
            $errkey = '-';
          }
          elseif (is_string($error)) {
            $errmsg = $error;
            $errkey = '-';
          }
          else {
            // Normal CC error structure.
            $errmsg = (!property_exists($error, 'error_message') || !isset($error->error_message)) ?
              'ConstantContact Error' : $error->error_message;
            $errkey = (!property_exists($error, 'error_key') ||  !isset($error->error_key)) ?
              '-' : $error->error_key;
          }
        }
      }
      $this->errorMessage = $errmsg;
      // Log the error unless it's a 409 conflict (handled by caller).
      if ($this->httpResponseCode != 409) {
        $this->apiError($errkey, $errmsg);
      }

      $result = NULL;
    }
    return $result;
  }

  /**
   * Add user to constant contact emails.
   *
   * @string $firstname - contact's first name.
   * @string $lastname - contact's last name.
   * @string $mail - contact's last name.
   *
   * Try to add contact and return new contact id
   * generated by Constant Contact, or existing contact id if
   * user's email is already registered as a contact.
   * Returns 0 if error adding contact
   */
  public function addContact($firstname, $lastname, $mail) {
    $cc_contact = [
      'email_address' => [
        'address' => $mail,
        'permission_to_send' => 'implicit',
      ],
      'first_name' => $firstname,
      'last_name' => $lastname,
      'create_source' => 'Account',
    ];
    $cc_contact = json_encode($cc_contact);

    $this->supressErrDisplay = TRUE;
    $new_contact = $this->apiCall('/contacts', $cc_contact, 'POST');

    // If reposonse is resource conflict, that means the email is already a contact but
    // we somehow unset the Constant Contact person id for this person's record and it
    // needs to be reset in our database.
    // See if the error message contains the Id, which it usually does.
    if ($this->httpResponseCode == 409) {

      // See if the error message contains a contact id. Message will look like this:
      // Validation failed: Email already exists for contact 61d00338-4bd5-11ed-8c0a-fa163ec17584.
      if (preg_match('/.{8}-.{4}-.{4}-.{4}-.{12}/', $this->errorMessage, $match)) {
        return $match[0];
      }
    }

    if (empty($new_contact)) {
      // Log the HTTP response code for debugging intermittent failures
      \Drupal::logger('access_affinitygroup')->warning('addContact failed for @mail: HTTP @code - @msg', [
        '@mail' => $mail,
        '@code' => $this->httpResponseCode,
        '@msg' => $this->errorMessage ?? 'no error message',
      ]);
      return 0;
    }
    else {
      return $new_contact->contact_id;
    }
  }

  /**
   * Update user info in constant contact.
   *
   * @string $ccId - contact's constant contact id.
   * @string $firstname - contact's first name.
   * @string $lastname - contact's last name.
   * @string $mail - contact's last name.
   *
   * @return bool
   *   TRUE when Constant Contact accepted the update.
   */
  public function updateContact($ccId, $firstname, $lastname, $mail) {
    $contact = [
      'email_address' => [
        'address' => $mail,
        'permission_to_send' => 'implicit',
      ],
      'first_name' => $firstname,
      'last_name' => $lastname,
      'create_source' => 'Account',
      'update_source' => 'Account',
    ];
    $contact = json_encode($contact);
    \Drupal::logger('cron_affinitygroup')->notice("Update CC $ccId, $firstname, $lastname, $mail");

    $this->apiCall("/contacts/$ccId", $contact, 'PUT');
    $code = (int) $this->getHttpResponseCode();
    if (!CcLogic::httpSucceeded($code)) {
      \Drupal::logger('access_affinitygroup')->warning('Constant Contact updateContact failed for contact @id: HTTP @code - @msg', [
        '@id' => $ccId,
        '@code' => $code,
        '@msg' => $this->getErrorMessage() ?? 'no error message',
      ]);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Returns the HTTP response code from the most recent apiCall().
   *
   * @return int|null
   */
  public function getResponseCode() {
    return $this->httpResponseCode;
  }

  /**
   * Check if a valid connection can be made to constant contact.
   *
   * @return bool
   */
  public function getConnectionStatus() {

    if (empty($this->accessToken) || empty($this->refreshToken)) {
      return FALSE;
    }
    $this->apiCall('/account/summary');
    return ($this->httpResponseCode == 200);
  }

  /**
   * Save new access_token.
   */
  private function setAccessToken($access_token) {
    $tokenjson = \Drupal::state()->get('access_affinitygroup.access_token');
    $env = $this->environment;

    $token_array = $tokenjson ? json_decode($tokenjson, TRUE) : [];
    $token_array[$env] = $access_token;
    \Drupal::state()->set('access_affinitygroup.access_token', json_encode($token_array));
    // Store the per-env value (symmetric with getAppToken()), not the JSON blob.
    $this->accessToken = $access_token;
  }

  /**
   * Get access_token.
   */
  private function getAppToken() {
    $tokenjson = \Drupal::state()->get('access_affinitygroup.access_token');
    $env = $this->environment;

    $token_array = is_string($tokenjson) ? json_decode($tokenjson, TRUE) : [];
    if (is_array($token_array) && array_key_exists($env, $token_array)) {
      $this->accessToken = $token_array[$env];
    } else {
      $this->accessToken = null;
    }

    return $this->accessToken;
  }

  /**
   * Get refresh_token.
   */
  private function getRefreshToken() {
    $tokenjson = \Drupal::state()->get('access_affinitygroup.refresh_token');
    $env = $this->environment;

    $token_array = is_string($tokenjson) ? json_decode($tokenjson, TRUE) : [];
    if (is_array($token_array) && array_key_exists($env, $token_array)) {
      $this->refreshToken = $token_array[$env];
    } else {
      $this->refreshToken = null;
    }

    return $this->refreshToken;
  }

  /**
   * Get clear tokens.
   */
  public function clearTokens() {
    $this->setRefreshToken('');
    $this->setAccessToken('');
  }


  /**
   * Save new refresh_token.
   */
  private function setRefreshToken($refresh_token) {
    $tokenjson = \Drupal::state()->get('access_affinitygroup.refresh_token');
    $env = $this->environment;

    $token_array = $tokenjson ? json_decode($tokenjson, TRUE) : [];
    $token_array[$env] = $refresh_token;
    \Drupal::state()->set('access_affinitygroup.refresh_token', json_encode($token_array));
    // Store the per-env value (symmetric with getRefreshToken()), not the JSON blob.
    $this->refreshToken = $refresh_token;
  }

  /*
   * This function can be used to exchange an authorization code for an access token.
   * Make this call by passing in the code present when the account owner is redirected back to you.
   * The response will contain an 'access_token' and 'refresh_token'
   */

  /**
   * @param  $redirectURI
   *   - URL Encoded Redirect URI
   * @param  $clientId
   *   - API Key
   * @param  $clientSecret
   *   - API Secret
   * @param  $code
   *   - Authorization Code
   * @return string - JSON String of results
   */
  private function getAccessToken($redirectURI, $clientId, $clientSecret, $code) {
    // Use cURL to get access token and refresh token.
    $ch = curl_init();

    // Define base URL.
    $base = 'https://authz.constantcontact.com/oauth2/default/v1/token';

    // Create full request URL.
    $url = $base . '?code=' . $code . '&redirect_uri=' . $redirectURI . '&grant_type=authorization_code';
    curl_setopt($ch, CURLOPT_URL, $url);

    // Set authorization header
    // Make string of "API_KEY:SECRET".
    $auth = $clientId . ':' . $clientSecret;
    // Base64 encode it.
    $credentials = base64_encode($auth);
    // Create and set the Authorization header to use the encoded credentials, and set the Content-Type header.
    $authorization = 'Authorization: Basic ' . $credentials;
    curl_setopt($ch, CURLOPT_HTTPHEADER, [$authorization, 'Content-Type: application/x-www-form-urlencoded']);

    // Set method and to expect response.
    curl_setopt($ch, CURLOPT_POST, TRUE);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);

    // Make the call.
    $result = curl_exec($ch);
    curl_close($ch);
    return $result;
  }

}

/**
 * Return error msg, or NULL if not error (in 200's)
 *
 * @todo Perhaps we only check for 401 + just show code num otherwise
 */
function getHttpErrMsg($httpCode) {

  if ($httpCode < 300) {
    return NULL;
  }

  switch ($httpCode) {
    case 400:
      $m = 'Bad request. Either the JSON was malformed or there was a data validation error.';
      break;

    case 401:
      $m = 'The Access Token used is invalid.';
      break;

    case 403:
      $m = 'Forbidden request. You lack the necessary scopes, you lack the necessary user privileges, or the application is deactivated.';
      break;

    case 409:
      $m = 'Conflict. The resource you are creating or updating conflicts with an existing resource.';
      break;

    case 415:
      $m = 'Unsupported Media Type; the payload must be in JSON format, and Content-Type must be application/json';
      break;

    case 429:
      $m = 'Too Many Requests. Rate limit exceeded.';
      break;

    case 500:
      $m = 'There was a problem with our internal service.';
      break;

    case 503:
      $m = 'Our internal service is temporarily unavailable.';
      break;

    default:
      $m = 'HTTP error code: ' . $httpCode;
  }
  return 'Constant Contact: ' . $m;
}
