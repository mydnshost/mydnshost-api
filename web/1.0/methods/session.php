<?php

	$router->addRoute('(GET|DELETE)', '/session', new class extends RouterMethod {
		function check() {
			$user = $this->getContextKey('user');
			if ($user == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}
		}

		function get() {
			// A session only knows who it is for, so one created while
			// impersonating would look like the user had logged in themselves.
			if ($this->hasContextKey('impersonator')) {
				$this->getContextKey('response')->sendError('Sessions can not be created while impersonating.');
			}

			session_start(['use_cookies' => '0', 'cache_limiter' => '']);
			$_SESSION['access'] = $this->getContextKey('access');
			if ($this->hasContextKey('domainkey')) {
				$_SESSION['domainkey'] = $this->getContextKey('domainkey')->getID();
			} else {
				$_SESSION['userid'] = $this->getContextKey('user')->getID();
				// A session lasts for as long as the thing that created it is
				// still valid.
				if ($this->hasContextKey('passkey')) {
					$_SESSION['passkeyid'] = $this->getContextKey('passkey')->getID();
				} else if ($this->hasContextKey('key')) {
					$_SESSION['keyid'] = $this->getContextKey('key')->getID();
				} else {
					// User logged in using a username/password not a key
					// we want to invalidate sessions if this changes.
					$_SESSION['nonce'] = $this->getContextKey('user')->getPasswordNonce();
				}
			}
			session_commit();

			$this->getContextKey('response')->data(['session' => session_id()]);
			return true;
		}

		function delete() {
			if ($this->hasContextKey('sessionid')) {
				session_id($this->getContextKey('sessionid'));
				session_start(['use_cookies' => '0', 'cache_limiter' => '']);
				unset($_SESSION['userid']);
				unset($_SESSION['domainkey']);
				unset($_SESSION['access']);
				unset($_SESSION['keyid']);
				unset($_SESSION['passkeyid']);
				unset($_SESSION['nonce']);
				session_destroy();
				session_commit();

				$this->getContextKey('response')->data(['session' => '']);
			} else {
				$this->getContextKey('response')->sendError('No current session.');
			}
			return true;
		}
	});

	$router->post('/session/admintoken', new class extends RouterMethod {
		function check() {
			$user = $this->getContextKey('user');
			if ($user == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}
		}

		function run() {
			if (!getAdminElevationEnabled()) {
				$this->getContextKey('response')->sendError('Admin elevation is not enabled.');
			}

			$data = $this->getContextKey('data');
			$user = $this->getContextKey('user');
			$db = $this->getContextKey('db');
			$elevationType = getAdminElevationType();

			if (isset($data['data']['webauthn']) && in_array($elevationType, ['2fa', 'password'])) {
				// Response to a challenge from /session/webauthn/challenge,
				// which decided which keys are good enough for this type of
				// elevation.
				if (WebAuthn::checkChallengeResponse($db, 'elevate', $user, $data['data']['webauthn']) === FALSE) {
					$this->getContextKey('response')->sendError('Invalid passkey.');
				}
			} else if ($elevationType === '2fa') {
				if (!isset($data['data']['code']) || empty($data['data']['code'])) {
					$this->getContextKey('response')->sendError('2FA code is required.');
				}

				$testCode = $data['data']['code'];

				// Load active 2FA keys for this user.
				$possibleKeys = TwoFactorKey::getSearch($db)
					->where('user_id', $user->getID())
					->where('active', 'true')
					->find('key');

				$keys = [];
				foreach ($possibleKeys as $key) {
					if ($key->isUsableKey($user)) { $keys[] = $key; }
				}

				if (count($keys) === 0) {
					$this->getContextKey('response')->sendError('2FA is required for admin elevation. Please set up 2FA first.');
				}

				$valid = false;
				foreach ($keys as $key) {
					if ($key->isCode() && $key->verify($testCode, 1)) {
						$valid = true;
						$key->setLastUsed(time())->save();
						break;
					}
				}

				if (!$valid) {
					$this->getContextKey('response')->sendError('Invalid 2FA code.');
				}
			} else if ($elevationType === 'password') {
				if (!isset($data['data']['password']) || empty($data['data']['password'])) {
					$this->getContextKey('response')->sendError('Password is required.');
				}

				if (!$user->checkPassword($data['data']['password'])) {
					$this->getContextKey('response')->sendError('Invalid password.');
				}
			} else {
				$this->getContextKey('response')->sendError('Unknown admin elevation type configured.');
			}

			// Build the admin token JWT.
			$ttl = getAdminElevationTTL();
			$payload = [
				'iat' => time(),
				'exp' => time() + $ttl,
				'iss' => getSiteName(),
				'type' => 'admin_elevation',
				'userid' => $user->getID(),
			];

			$token = ReallySimpleJWT\Token::customPayload($payload, getAdminJWTSecret());

			$this->getContextKey('response')->data([
				'admintoken' => $token,
				'expires' => time() + $ttl,
			]);
			return true;
		}
	});

	$router->addRoute('GET', '/session/webauthn/challenge', new class extends RouterMethod {
		function check() {
			$user = $this->getContextKey('user');
			if ($user == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}
		}

		function get() {
			$user = $this->getContextKey('user');
			$db = $this->getContextKey('db');
			$purpose = isset($_REQUEST['purpose']) ? $_REQUEST['purpose'] : '';

			if ($this->hasContextKey('domainkey') || !WebAuthn::isAvailable()) {
				$this->getContextKey('response')->sendError('Passkeys are not available.');
			}

			// Anything that would otherwise need a password needs a passkey
			// that has verified the user. A security key that hasn't only
			// proves possession, so can only stand in for a 2FA code.
			if ($purpose == 'elevate' && getAdminElevationEnabled() && getAdminElevationType() == '2fa') {
				$passwordEquivalent = false;
			} else if ($purpose == 'elevate' && getAdminElevationEnabled() && getAdminElevationType() == 'password') {
				$passwordEquivalent = true;
			} else if ($purpose == 'delete') {
				$passwordEquivalent = false;
			} else if ($purpose == 'reauth') {
				$passwordEquivalent = true;
			} else {
				$this->getContextKey('response')->sendError('Unknown purpose.');
			}

			$keys = WebAuthn::getUsableKeys($db, $user, $passwordEquivalent);
			if (empty($keys)) {
				$this->getContextKey('response')->sendError('No usable passkeys.');
			}

			$this->getContextKey('response')->data(WebAuthn::createChallenge($purpose, $user, $keys, $passwordEquivalent));
			return true;
		}
	});

	$router->post('/session/webauthn/verify', new class extends RouterMethod {
		function check() {
			$user = $this->getContextKey('user');
			if ($user == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}
		}

		function run() {
			$data = $this->getContextKey('data');

			// Lets a client check that it is still the user using it, in
			// the same way that it could by trying their password again.
			$valid = isset($data['data']) && WebAuthn::checkChallengeResponse($this->getContextKey('db'), 'reauth', $this->getContextKey('user'), $data['data']) !== FALSE;
			if (!$valid) {
				$this->getContextKey('response')->sendError('Invalid passkey.');
			}

			$this->getContextKey('response')->data(['valid' => true]);
			return true;
		}
	});

	$router->get('/session/passkey/challenge', new class extends RouterMethod {
		function run() {
			if (!WebAuthn::isAvailable()) {
				$this->getContextKey('response')->sendError('Passkeys are not available.');
			}

			// We don't know who this is, so can't say which passkeys to use.
			$this->getContextKey('response')->data(WebAuthn::createChallenge('passwordless', FALSE, [], true));
			return true;
		}
	});

	$router->post('/session/passkey/verify', new class extends RouterMethod {
		function run() {
			$data = $this->getContextKey('data');

			$result = isset($data['data']) ? WebAuthn::checkUnknownUserChallengeResponse($this->getContextKey('db'), 'passwordless', $data['data']) : FALSE;
			if ($result === FALSE) {
				$this->getContextKey('response')->setErrorCode('401', 'Unauthorized');
				$this->getContextKey('response')->sendError('Invalid passkey.');
			}
			[$passkey, $user] = $result;

			// We're not a normal login, so nothing else has checked this.
			if ($user->isDisabled()) {
				$reason = $user->getDisabledReason();
				$this->getContextKey('response')->setErrorCode('403', 'Forbidden');
				$this->getContextKey('response')->sendError('Access denied.', empty($reason) ? [] : 'Account has been suspended: ' . $reason);
			}

			// Same as /session/jwt gives out, but tied to the passkey rather
			// than the password.
			$payload = [
				'iat' => time(),
				'exp' => time() + 3600,
				'iss' => getSiteName(),
				'access' => [],
				'userid' => $user->getID(),
				'passkeyid' => $passkey->getID(),
			];

			$token = ReallySimpleJWT\Token::customPayload($payload, getJWTSecret());

			$this->getContextKey('response')->data(['token' => $token]);
			return true;
		}
	});

	$router->addRoute('GET', '/session/jwt', new class extends RouterMethod {
		function check() {
			$user = $this->getContextKey('user');
			if ($user == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}
		}

		function get() {
			// A token only knows who it is for, so one created while
			// impersonating would look like the user had logged in themselves.
			if ($this->hasContextKey('impersonator')) {
				$this->getContextKey('response')->sendError('Tokens can not be created while impersonating.');
			}

			$payload = [
				'iat' => time(),
				'exp' => time() + 3600,
				'iss' => getSiteName(),
				'access' => [], // $this->getContextKey('access');
			];

			if ($this->hasContextKey('domainkey')) {
				$payload['domainkey'] = $this->getContextKey('domainkey')->getID();
			} else {
				$payload['userid'] = $this->getContextKey('user')->getID();
				// A session lasts for as long as the thing that created it is
				// still valid.
				if ($this->hasContextKey('passkey')) {
					$payload['passkeyid'] = $this->getContextKey('passkey')->getID();
				} else if ($this->hasContextKey('key')) {
					$payload['keyid'] = $this->getContextKey('key')->getID();
				} else {
					// User logged in using a username/password not a key
					// we want to invalidate sessions if this changes.
					$payload['nonce'] = $this->getContextKey('user')->getPasswordNonce();
				}
			}

			$token = ReallySimpleJWT\Token::customPayload($payload, getJWTSecret());

			$this->getContextKey('response')->data(['token' => $token]);
			return true;
		}
	});

	$router->addRoute('GET', '/session/2fa_push/check', new class extends RouterMethod {
		function check() {
			$user = $this->getContextKey('user');
			if ($user == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}
		}

		function get() {
			$user = $this->getContextKey('user');
			$db = $this->getContextKey('db');
			$possibleKeys = TwoFactorKey::getSearch($db)->where('user_id', $user->getID())->where('active', 'true')->find('key');

			$keys = [];
			foreach ($possibleKeys as $key) { if ($key->isUsableKey($user)) { $keys[] = $key; } }

			$hasPushKey = false;
			$hasCodeKey = false;
			$hasWebAuthnKey = false;

			foreach ($keys as $key) {
				if ($key->isPush()) { $hasPushKey = true; }
				if ($key->isCode()) { $hasCodeKey = true; }
				if ($key->isWebAuthn()) { $hasWebAuthnKey = true; }
			}

			$this->getContextKey('response')->data(['hasPushKey' => $hasPushKey, 'hasCodeKey' => $hasCodeKey, 'hasWebAuthnKey' => $hasWebAuthnKey]);
			return true;
		}
	});

	$router->addRoute('GET', '/session/2fa_push', new class extends RouterMethod {
		function check() {
			$user = $this->getContextKey('user');
			if ($user == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}
		}

		function get() {
			$user = $this->getContextKey('user');
			$db = $this->getContextKey('db');
			$possibleKeys = TwoFactorKey::getSearch($db)->where('user_id', $user->getID())->where('active', 'true')->find('key');

			$keys = [];
			foreach ($possibleKeys as $key) { if ($key->isUsableKey($user)) { $keys[] = $key; } }

			$hasPushKey = false;

			foreach ($keys as $key) {
				if ($key->isPush()) { $hasPushKey = true; }

				if ($key->isPush() && $key->pushVerify('2FA Request for ' . getSiteName())) {
					// Valid push.

					// Create a new short-term key.
					$tempKey = (new TwoFactorKey($db))->setUserID($user->getID())->setCreated(time());
					$tempKey->setDescription('2FA Session Token');
					$tempKey->setType('plain')->setKey(true)->setOneTime(true)->setInternal(true)->setActive(true)->setExpires(time() + 30);
					$tempKey->save();

					$this->getContextKey('response')->data(['pushcode' => $tempKey->getKey()]);
					return true;
				}
			}

			if ($hasPushKey) {
				$this->getContextKey('response')->setErrorCode('403', 'Forbidden');
				$this->getContextKey('response')->sendError('Failed.', '2FA Push Failed');
			} else {
				$this->getContextKey('response')->setErrorCode('403', 'Forbidden');
				$this->getContextKey('response')->sendError('Failed.', 'No 2FA Push Keys Found');
			}
		}
	});
