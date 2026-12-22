<?php
	use shanemcc\phpdb\DB;

	// We only output json.
	header('Content-Type: application/json');

	// Allow access from anywhere.
	foreach (['Origin', 'Method', 'Headers'] as $h) {
		$requestHeader = 'Access-Control-Request-' . $h;
		$requestHeader = str_replace('Access-Control-Request-Origin', 'Origin', $h); // Origin is special.
		$requestHeader = 'HTTP_' . str_replace('-', '_', strtoupper($h));

		header('Access-Control-Allow-' . $h . ': ' . (isset($_SERVER[$requestHeader]) ? $_SERVER[$requestHeader] : '*'));
	}
	if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
		die();
	}

	require_once(dirname(__FILE__) . '/functions.php');
	require_once(dirname(__FILE__) . '/response.php');

	if (!isset($router)) { $router = new MethodRouter(); }
	if (!defined('AUTOLOAD_METHODS') || !AUTOLOAD_METHODS) {
		foreach (recursiveFindFiles(__DIR__ . '/methods') as $file) { include_once($file); }
	}

	// Set the session handler.
	checkSessionHandler();

	// Initial response object.
	$resp = new api_response();

	// Figure out the method requested
	//
	// This will find the method path relative to where we are, this lets us
	// run in subdomains or at the root of the domain.
	// Firstly find the current path.
	$path = dirname($_SERVER['SCRIPT_FILENAME']);
	$path = preg_replace('#^' . preg_quote($_SERVER['DOCUMENT_ROOT']) . '#', '/', $path);
	$path = preg_replace('#^/+#', '/', $path);
	// Then remove that from the request URI to get the relative path requested
	$method = preg_replace('#^' . preg_quote($path . '/') . '#', '', $_SERVER['REQUEST_URI']);
	// Remove any query strings.
	$method = preg_replace('#\?.*$#', '', $method);
	// Remove leading /
	$method = preg_replace('#^/+#', '', $method);
	// remove multiple / in a row
	$method = preg_replace('#/+#', '/', $method);
	// We have our method!
	$resp->method($method);

	if (empty($method)) {
		$resp->setErrorCode('404', 'Not Found');

		if (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'text/html') !== false && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') === false) {
			// Probably a browser, redirect somewhere useful.
			$resp->setErrorCode('303', 'See Other');
			header('Location: ./docs');
		}

		$resp->sendError('Method required.');
	}

	// Request Method
	$requestMethod = $_SERVER['REQUEST_METHOD'];
	// Allow request method hacks for things that can't do it right.
	if (isset($_SERVER['HTTP_X_REQUEST_METHOD'])) {
		$requestMethod = $_SERVER['HTTP_X_REQUEST_METHOD'];
	}
	// Treat PUT and POST the same.
	if ($requestMethod == "PUT") { $requestMethod = "POST"; }

	// If we have POST/PUT data, retrieve it.
	$postdata = file_get_contents("php://input");
	// Allow passing a ?data= GET/POST parameter for compatability.
	if (empty($postdata) && isset($_REQUEST['data'])) {
		$postdata = $_REQUEST['data'];
	}

	// Now decode the postdata...
	if (!empty($postdata)) {
		$postdata = @json_decode($postdata, TRUE);
		if ($postdata == null) {
			$resp->sendError('Error with input.');
		}
	} else {
		$postdata = array();
	}

	// Get request ID
	if (array_key_exists('reqid', $postdata)) {
		$resp->reqid($postdata['reqid']);
	} else if (isset($_SERVER['HTTP_X_REQUEST_ID'])) {
		$postdata['reqid'] = $_SERVER['HTTP_X_REQUEST_ID'];
		$resp->reqid($postdata['reqid']);
	}

	// Look for impersonation header.
	if (isset($_SERVER['HTTP_X_IMPERSONATE'])) {
		$postdata['impersonate'] = ['email', $_SERVER['HTTP_X_IMPERSONATE']];
	} else if (isset($_SERVER['HTTP_X_IMPERSONATE_ID'])) {
		$postdata['impersonate'] = ['id', $_SERVER['HTTP_X_IMPERSONATE_ID']];
	}

	// Set the execution context, used by API Methods.
	$context = ['response' => $resp,
	            'data' => $postdata,
	            'db' => DB::get(),
	           ];

	// Look for authentication.
	// This can either be a session ID from a previous login, or for new logins
	// this can be a USER/PASSWORD Basic auth, or an API Key.
	//
	// Priority:
	//   - Session
	//   - API Keys
	//   - Basic Auth
	//
	// If you attempt to use multiple, then we only try the first one.
	$user = FALSE;

	$errorExtraData = [];

	$bearerToken = getBearerToken();
	$hasBearer = $bearerToken != NULL;
	$hasSessionID = isset($_SERVER['HTTP_X_SESSION_ID']);
	$keyRegex = '/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/i';

	// If the provided password looks like an API Key, then we can consider it to be one.
	if (!$hasBearer && !$hasSessionID && isset($_SERVER['PHP_AUTH_USER']) && isset($_SERVER['PHP_AUTH_PW']) && preg_match($keyRegex, $_SERVER['PHP_AUTH_PW'])) {
		$isEmail = strpos($_SERVER['PHP_AUTH_USER'], '@') !== FALSE;
		if ($isEmail) {
			// Treat this the same as providing HTTP_X_API_USER and HTTP_X_API_KEY
			// unless the password provided is actually the right password...
			$user = User::loadFromEmail($context['db'], $_SERVER['PHP_AUTH_USER']);
			if ($user !== FALSE && !$user->checkPassword($_SERVER['PHP_AUTH_PW'])) {
				$_SERVER['HTTP_X_API_USER'] = $_SERVER['PHP_AUTH_USER'];
				$_SERVER['HTTP_X_API_KEY'] = $_SERVER['PHP_AUTH_PW'];
			}
			unset($user);
		} else {
			// Treat this the same as providing HTTP_X_DOMAIN and HTTP_X_DOMAIN_KEY
			$_SERVER['HTTP_X_DOMAIN'] = $_SERVER['PHP_AUTH_USER'];
			$_SERVER['HTTP_X_DOMAIN_KEY'] = $_SERVER['PHP_AUTH_PW'];
		}
	}


	if ($hasBearer || $hasSessionID) {
		$authPayload = [];


		if ($hasBearer && ReallySimpleJWT\Token::validate($bearerToken, getJWTSecret()) && ReallySimpleJWT\Token::validateExpiration($bearerToken)) {
			$authPayload = ReallySimpleJWT\Token::getPayload($bearerToken, getJWTSecret());
		} else if ($hasSessionID) {
			session_id($_SERVER['HTTP_X_SESSION_ID']);
			session_start(['use_cookies' => '0', 'cache_limiter' => '']);

			$authPayload = $_SESSION;
		}

		if (isset($authPayload['userid']) && isset($authPayload['access'])) {
			$user = User::load($context['db'], $authPayload['userid']);
			$key = FALSE;

			if (isset($authPayload['keyid'])) {
				$key = APIKey::load($context['db'], $authPayload['keyid']);

				if ($key != FALSE) {
					$key->setLastUsed(time())->save();
				} else {
					// Key no longer exists, so session is no longer valid.
					$user = FALSE;
				}
			}

			if (isset($authPayload['nonce'])) {
				if ($user === FALSE || !getSystemLocalLoginEnabled() || $authPayload['nonce'] != $user->getPasswordNonce()) {
					// Password changed (or can't be used), so session is no
					// longer valid.
					$user = FALSE;
				}
			}

			$passkey = FALSE;
			if (isset($authPayload['passkeyid'])) {
				$passkey = ($user !== FALSE) ? TwoFactorKey::loadFromUserKey($context['db'], $user->getID(), $authPayload['passkeyid']) : FALSE;

				if ($passkey === FALSE || !getSystemLocalLoginEnabled() || $passkey->getType() != 'passkey' || !$passkey->isUsableKey($user)) {
					// Passkey that logged in can no longer be used, so
					// session is no longer valid.
					$user = FALSE;
				}
			}

			$identity = FALSE;
			if (isset($authPayload['identityid'])) {
				$identity = ($user !== FALSE) ? $user->getIdentity() : FALSE;

				if ($identity === FALSE || $identity->getID() !== $authPayload['identityid']) {
					// User is no longer linked to the SSO identity that
					// logged in, so session is no longer valid.
					$user = FALSE;
				}
			}

			if ($user !== FALSE) {
				getKnownDevice($user, $context);

				if ($hasBearer) {
					$context['jwttoken'] = $bearerToken;
				} else if ($hasSessionID) {
					$context['sessionid'] = $_SERVER['HTTP_X_SESSION_ID'];
				}
				$context['user'] = $user;
				$context['access'] = getAccessPermissions($user, ($key == false ? null : $key), false);
				if ($key != false) {
					$context['key'] = $key;
				}
				if ($passkey !== FALSE) {
					$context['passkey'] = $passkey;
				}
				if ($identity !== FALSE) {
					$context['identity'] = $identity;
				}
			}
		} else if (isset($authPayload['domainkey']) && isset($authPayload['access'])) {
			$key = DomainKey::load($context['db'], $authPayload['domainkey']);

			if ($key != FALSE) {
				$user = $key->getDomainKeyUser();

				if ($hasBearer) {
					$context['jwttoken'] = $bearerToken;
				} else if ($hasSessionID) {
					$context['sessionid'] = $_SERVER['HTTP_X_SESSION_ID'];
				}
				$context['user'] = $user;
				$context['access'] = ['domains_read' => true, 'domains_write' => (true && $key->getDomainWrite())];
				$context['domainkey'] = $key;
				$key->setLastUsed(time())->save();
			}
		}

		if ($hasSessionID) { session_commit(); }
	} else if (isset($_SERVER['HTTP_X_API_USER']) && isset($_SERVER['HTTP_X_API_KEY'])) {
		$user = User::loadFromEmail($context['db'], $_SERVER['HTTP_X_API_USER']);
		if ($user != FALSE) {
			$key = APIKey::loadFromUserKey($context['db'], $user->getID(), $_SERVER['HTTP_X_API_KEY']);

			if ($key != FALSE) {
				$context['user'] = $user;
				$context['access'] = getAccessPermissions($user, $key, false);
				$context['key'] = $key;
				$key->setLastUsed(time())->save();
			} else {
				// Invalid Key, reset user.
				$user = FALSE;
			}
		}
	} else if (isset($_SERVER['HTTP_X_DOMAIN']) && isset($_SERVER['HTTP_X_DOMAIN_KEY'])) {
		$domain = Domain::loadFromDomain($context['db'], $_SERVER['HTTP_X_DOMAIN']);
		if ($domain != FALSE) {
			$key = DomainKey::loadFromDomainKey($context['db'], $domain->getID(), $_SERVER['HTTP_X_DOMAIN_KEY']);

			if ($key != FALSE) {
				$user = $key->getDomainKeyUser();

				$context['user'] = $user;
				$context['access'] = ['domains_read' => true, 'domains_write' => (true && $key->getDomainWrite())];
				$context['domainkey'] = $key;
				$key->setLastUsed(time())->save();
			}
		}
	} else if (isset($_SERVER['PHP_AUTH_USER']) && isset($_SERVER['PHP_AUTH_PW'])) {
		$user = User::loadFromEmail($context['db'], $_SERVER['PHP_AUTH_USER']);

		if ($user !== FALSE && getSystemLocalLoginEnabled() && $user->checkPassword($_SERVER['PHP_AUTH_PW'])) {
			$possibleKeys = TwoFactorKey::getSearch($context['db'])->where('user_id', $user->getID())->where('active', 'true')->find('key');

			// Don't check 2FA keys if we have a valid saved device.
			getKnownDevice($user, $context);
			if (isset($context['device'])) {
				$possibleKeys = [];
			}

			$keys = [];
			foreach ($possibleKeys as $key) { if ($key->isUsableKey($user)) { $keys[] = $key; } }

			$valid = true;
			if (count($keys) > 0) {
				$valid = false;
				$testCode = isset($_SERVER['HTTP_X_2FA_KEY']) ? $_SERVER['HTTP_X_2FA_KEY'] : NULL;
				$webauthnResponse = isset($_SERVER['HTTP_X_2FA_WEBAUTHN']) ? $_SERVER['HTTP_X_2FA_WEBAUTHN'] : NULL;
				$tryPush = isset($_SERVER['HTTP_X_2FA_PUSH']) && parseBool($_SERVER['HTTP_X_2FA_PUSH']) && $user->getPermission('2fa_push');

				if ($testCode !== NULL) {
					foreach ($keys as $key) {
						if ($key->isCode() && $key->verify($testCode, 1)) {
							$valid = true;
							$key->setLastUsed(time())->save();
							saveKnownDevice($user, $context);
							break;
						}
					}
					$errorExtraData = '2FA key invalid.';
					$resp->setHeader('login_error', '2fa_invalid');
				} else if ($webauthnResponse !== NULL) {
					// Response to a challenge we gave out earlier, which is
					// base64url encoded json.
					$webauthnResponse = json_decode(WebAuthn::base64UrlDecode($webauthnResponse), true);
					if (WebAuthn::checkChallengeResponse($context['db'], 'login2fa', $user, $webauthnResponse) !== FALSE) {
						$valid = true;
						saveKnownDevice($user, $context);
					}
					$errorExtraData = '2FA key invalid.';
					$resp->setHeader('login_error', '2fa_invalid');
				} else if ($tryPush) {
					foreach ($keys as $key) {
						if ($key->isPush() && $key->pushVerify('Login to ' . $config['sitename'])) {
							// Valid push.

							// Create a new short-term key.
							$tempKey = (new TwoFactorKey($context['db']))->setUserID($user->getID())->setCreated(time());
							$tempKey->setDescription('Push Login Token');
							$tempKey->setType('plain')->setKey(true)->setOneTime(true)->setInternal(true)->setActive(true)->setExpires(time() + 30);
							$tempKey->save();

							// Let the user know the key code.
							$errorExtraData = '2FA key required.';
							$resp->setHeader('login_error', '2fa_required');
							$resp->setHeader('pushcode', $tempKey->getKey());
						}
					}
				} else {
					$errorExtraData = '2FA key required.';
					$resp->setHeader('login_error', '2fa_required');

					foreach ($keys as $key) {
						if ($key->isCode()) {
							$resp->setHeader('2fa_code', '2fa code supported');
							break;
						}
					}

					if ($user->getPermission('2fa_push')) {
						foreach ($keys as $key) {
							if ($key->isPush()) {
								$resp->setHeader('2fa_push', '2fa push supported');
								break;
							}
						}
					}

					$webauthnKeys = [];
					foreach ($keys as $key) { if ($key->isWebAuthn()) { $webauthnKeys[] = $key; } }

					if (!empty($webauthnKeys)) {
						$resp->setHeader('2fa_webauthn', '2fa webauthn supported');

						// Only give out a challenge when asked for one, not on
						// every password-only request.
						if (isset($_SERVER['HTTP_X_2FA_WEBAUTHN_CHALLENGE']) && parseBool($_SERVER['HTTP_X_2FA_WEBAUTHN_CHALLENGE'])) {
							try {
								$resp->setHeader('2fa_webauthn_options', WebAuthn::createChallenge('login2fa', $user, $webauthnKeys, false));
							} catch (Throwable $ex) { }
						}
					}
				}
			} else if (empty($keys) && isset($_SERVER['HTTP_X_2FA_KEY'])) {
				$errorExtraData = '2FA key provided but not required.';
				$resp->setHeader('login_error', '2fa_notrequired');
				$valid = false;
			}

			if ($valid) {
				$resp->removeHeader('login_error');
				$context['user'] = $user;
				$context['access'] = getAccessPermissions($user, null, false);
			} else {
				$user = FALSE;
			}
		} else {
			// Failed password check, reset user.
			$user = FALSE;
		}
	}

	// Is this account disabled?
	if ($user != FALSE && $user->isDisabled()) {
		$reason = $user->getDisabledReason();
		$user = FALSE;
		unset($context['user']);
		unset($context['access']);

		// If a reason has been specified, show it, otherwise we treat the
		// request as unauthenticated.
		if (!empty($reason)) {
			$resp->setErrorCode('403', 'Forbidden');
			$resp->sendError('Access denied.', 'Account has been suspended: ' . $reason);
		}
	}

	// Has their SSO provider told us that they can no longer log in, or gone
	// away entirely?
	//
	// This is only treated as unauthenticated rather than as an error, as they
	// might be trying to log in with it again.
	if ($user != FALSE && !SSO::isUserAllowed($user)) {
		$user = FALSE;
		unset($context['user']);
		unset($context['access']);

		$errorExtraData = ['SSO login is no longer valid.'];
		$resp->setHeader('login_error', 'sso_stale');
	}

	// Validate admin elevation token if provided.
	if (getAdminElevationEnabled() && isset($_SERVER['HTTP_X_ADMIN_TOKEN']) && isset($context['user'])) {
		$adminToken = $_SERVER['HTTP_X_ADMIN_TOKEN'];
		if (ReallySimpleJWT\Token::validate($adminToken, getAdminJWTSecret())) {
			$adminPayload = ReallySimpleJWT\Token::getPayload($adminToken, getAdminJWTSecret());
			if (isset($adminPayload['type']) && $adminPayload['type'] === 'admin_elevation'
				&& isset($adminPayload['userid']) && $adminPayload['userid'] == $context['user']->getID()
				&& isset($adminPayload['exp']) && $adminPayload['exp'] > time()) {
				$context['admin_elevated'] = true;
			}
		}
	}

	// Handle impersonation.
	if ($user != FALSE && array_key_exists('user', $context) && isset($postdata['impersonate'])) {
		if (isset($context['access']['impersonate_users']) && parseBool($context['access']['impersonate_users'])) {
			if (isset($context['key']) && !$context['key']->getAdminFeatures()) {
				$resp->sendError('Impersonation is not permitted with this key.');
			}

			// Require admin elevation for impersonation.
			if (getAdminElevationEnabled()) {
				if (!isset($context['key']) || !$context['key']->getAdminFeatures()) {
					if (!isset($context['admin_elevated']) || $context['admin_elevated'] !== true) {
						$resp->setErrorCode('403', 'Forbidden');
						$resp->setHeader('admin_elevation', 'required');
						$resp->sendError('Admin elevation required.');
					}
				}
			}

			if ($postdata['impersonate'][0] == 'id') {
				$impersonating = User::load($context['db'], $postdata['impersonate'][1]);
			} else if ($postdata['impersonate'][0] == 'email') {
				$impersonating = User::loadFromEmail($context['db'], $postdata['impersonate'][1]);
			} else {
				$impersonating = false;
			}

			if ($impersonating !== FALSE) {
				// All the API Methods only look for user, so change it.
				$context['user'] = $impersonating;
				if (isset($context['key'])) {
					$context['impersonatorkey'] = $context['key'];
					unset($context['key']);
				}
				if (isset($context['passkey'])) {
					$context['impersonatorpasskey'] = $context['passkey'];
					unset($context['passkey']);
				}
				if (isset($context['identity'])) {
					$context['impersonatoridentity'] = $context['identity'];
					unset($context['identity']);
				}
				$context['impersonator'] = $user;

				// Reset access to that of the user.
				$context['access'] = getAccessPermissions($impersonating, null, true);

				// Add some extra responses so that it's obvious what is happening.
				$resp->setHeader('impersonator', $user->getEmail());
				$resp->setHeader('impersonating', $impersonating->getEmail());
			} else {
				$resp->sendError('No such user to impersonate.');
			}
		} else {
			// Only admins can impersonate.
			$resp->setErrorCode('403', 'Forbidden');
			$resp->sendError('Access denied.');
		}
	}

	// Set actor context on EventQueue so all published events include who triggered them.
	if (isset($context['user'])) {
		$actor = ['email' => $context['user']->getEmail()];
		if (isset($context['domainkey'])) {
			$actor['type'] = 'domainkey';
			$actor['key'] = $context['domainkey']->getDescription();
			$actor['domain'] = $context['domainkey']->getDomain()->getDomainRaw();
		} else if (isset($context['key'])) {
			$actor['type'] = 'apikey';
			$actor['key'] = $context['key']->getDescription();
		} else {
			$actor['type'] = 'user';
		}
		if (isset($context['impersonator'])) {
			$actor['impersonator'] = $context['impersonator']->getEmail();
		}
		EventQueue::get()->setActor($actor);
	}

	// Now, look for the API Method that does what we want!
	try {
		$router->run($requestMethod, $method, $context);
		$resp->send();
	} catch (RouterMethod_NotAllowed $ex) {
		$resp->setErrorCode('405', 'Method Not Allowed');
		$resp->sendError('Unsupported request method (' . $requestMethod . ').');
	} catch (RouterMethod_NotFound $ex) {
		$resp->setErrorCode('404', 'Not Found');
		$resp->sendError('Unknown method requested (' . $method . ').');
	} catch (RouterMethod_NeedsAuthentication $ex) {
		if (!empty($ex->getMessage())) { $errorExtraData[] = $ex->getMessage(); }
		header('WWW-Authenticate: Basic realm="API"');
		$resp->setErrorCode('401', 'Unauthorized');
		$resp->sendError('Authentication required.', $errorExtraData);
	} catch (RouterMethod_AdminElevationRequired $ex) {
		$resp->setErrorCode('403', 'Forbidden');
		$resp->setHeader('admin_elevation', 'required');
		$resp->sendError('Admin elevation required.');
	} catch (RouterMethod_AccessDenied $ex) {
		if (!empty($ex->getMessage())) { $errorExtraData[] = $ex->getMessage(); }
		$resp->setErrorCode('403', 'Forbidden');
		$resp->sendError('Access denied.', $errorExtraData);
	} catch (RouterMethod_PermissionDenied $ex) {
		$resp->setErrorCode('403', 'Forbidden');
		$resp->sendError('Permission Denied', 'You do not have the required permission: ' . $ex->getMessage());
	} catch (Exception $ex) {
		$resp->setErrorCode('500', 'Internal Server Error');
		$resp->sendError('Internal Server Error.', $ex->getMessage());
	}

	// Shouldn't get here, but exit anyway just in case.
	$resp->sendError('Unknown error.');
