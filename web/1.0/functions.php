<?php
	// Global functions
	require_once(dirname(__FILE__) . '/../../functions.php');

	/**
	 * What access permissions does this account have?
	 * If an API Key is provided, a permission is only granted if both the
	 * user and the key allow it.
	 * (This only applies in cases where a permission can be set on a key)
	 *
	 * @param $user User to get permissions for.
	 * @param $key (Optional) API Key to limit permissions by.
	 * @param $impersonating (Optional) Are we impersonating this user?
	 * @return Array of permissions.
	 */
	function getAccessPermissions($user, $key = NULL, $impersonating = false) {
		$access = ['domains_read' => ($key == null) ? true : (true && $key->getDomainRead()),
		           'domains_write' => ($key == null) ? true : (true && $key->getDomainWrite()),
		           'user_read' => ($key == null) ? true : (true && $key->getUserRead()),
		           'user_write' => ($key == null) ? true : (true && $key->getUserWrite()),
		          ];

		foreach ($user->getPermissions() as $permission => $value) {
			if ($value) {
				$access[$permission] = true;
			}
		}

		// Disable all permissions if we have not accepted the minimum terms
		// version required to use the API except user_read and user_write.
		//
		// This will allow the user to still accept the new terms, or update
		// their user info/delete their account etc, but won't allow them to do
		// other useful things.
		if ($user->getAcceptTerms() < getSystemAPIMinimumTermsTime()) {
			foreach ($access as $permission => &$value) {
				if (!in_array($permission, User::getNoTermsPermissions())) {
					$value = false;
				}
			}
		}

		return $access;
	}

	/**
	 * After a successful 2FA login, remember the device being used if the
	 * client has asked us to, so that it can skip 2FA in future.
	 *
	 * @param $user User that has logged in.
	 * @param $context Execution context.
	 */
	function saveKnownDevice($user, &$context) {
		if (!isset($_SERVER['HTTP_X_2FA_SAVE_DEVICE']) && !isset($_SERVER['HTTP_X_2FA_DEVICE_ID'])) { return; }

		$resp = $context['response'];
		$device = (new TwoFactorDevice($context['db']))->setUserID($user->getID())->setCreated(time())->setLastUsed(time());

		if (isset($_SERVER['HTTP_X_2FA_DEVICE_ID'])) {
			$device->setDeviceID($_SERVER['HTTP_X_2FA_DEVICE_ID']);
			$resp->setHeader('device_id', $_SERVER['HTTP_X_2FA_DEVICE_ID']);
		} else {
			$device->setDeviceID(TRUE);
			$resp->setHeader('device_id', $device->getDeviceID());
		}

		if (isset($_SERVER['HTTP_X_2FA_SAVE_DEVICE']) && !empty($_SERVER['HTTP_X_2FA_SAVE_DEVICE']) && $_SERVER['HTTP_X_2FA_SAVE_DEVICE'] != '.') {
			$device->setDescription($_SERVER['HTTP_X_2FA_SAVE_DEVICE']);
		} else {
			$device->setDescription('Device ID: ' . $device->getDeviceID());
		}
		$resp->setHeader('device_name', $device->getDescription());
		try {
			$device->validate();
			$device->save();

			$context['device'] = $device;
		} catch (Exception $ex) {
			$resp->removeHeader('device_name');
			$resp->removeHeader('device_id');
		}
	}

	function getKnownDevice($user, &$context) {
		if ($user != false && isset($_SERVER['HTTP_X_2FA_DEVICE_ID'])) {
			$device = TwoFactorDevice::loadFromUserDeviceID($context['db'], $user->getID(), $_SERVER['HTTP_X_2FA_DEVICE_ID']);
			if ($device !== FALSE) {
				if ($device->getCreated() > time() - (60 * 60 * 24 * 30)) {
					$context['device'] = $device;
					$device->setLastUsed(time())->save();
				} else {
					$device->delete();
				}
			}
		}
	}

	/**
	 * Get what a session or token needs to know about how a user logged in.
	 *
	 * A session lasts for as long as the thing that created it is still valid,
	 * so it only ever has one of these.
	 *
	 * @param $user User that has logged in.
	 * @param $using What they used, one of UserIdentity, TwoFactorKey (for
	 *               passkeys), APIKey, or NULL if it was their password.
	 * @return Array to include in the session or token.
	 */
	function getLoginPayload($user, $using = NULL) {
		$payload = ['userid' => $user->getID()];

		if ($using instanceof UserIdentity) {
			$payload['identityid'] = $using->getID();
		} else if ($using instanceof TwoFactorKey) {
			$payload['passkeyid'] = $using->getID();
		} else if ($using instanceof APIKey) {
			$payload['keyid'] = $using->getID();
		} else {
			// User logged in using a username/password not a key
			// we want to invalidate sessions if this changes.
			$payload['nonce'] = $user->getPasswordNonce();
		}

		return $payload;
	}

	/**
	 * Create a token that can be used to authenticate.
	 *
	 * @param $payload Who the token is for, eg from getLoginPayload()
	 * @return Token
	 */
	function createLoginToken($payload) {
		return ReallySimpleJWT\Token::customPayload(['iat' => time(),
		                                              'exp' => time() + 3600,
		                                              'iss' => getSiteName(),
		                                              'access' => [],
		                                             ] + $payload, getJWTSecret());
	}

	/**
	 * Create a token that proves that a user has admin elevation, and give it
	 * to them.
	 *
	 * @param $user User that has been checked.
	 * @param $response Response to add it to.
	 */
	function sendAdminToken($user, $response) {
		$expires = time() + getAdminElevationTTL();
		$payload = [
			'iat' => time(),
			'exp' => $expires,
			'iss' => getSiteName(),
			'type' => 'admin_elevation',
			'userid' => $user->getID(),
		];

		$response->data([
			'admintoken' => ReallySimpleJWT\Token::customPayload($payload, getAdminJWTSecret()),
			'expires' => $expires,
		]);
	}

	/**
	 * Stop a login that doesn't go through the normal authentication if the
	 * user is disabled.
	 *
	 * @param $user User that is trying to log in.
	 * @param $response Response to send the error to.
	 */
	function checkLoginNotDisabled($user, $response) {
		if ($user->isDisabled()) {
			$reason = $user->getDisabledReason();
			$response->setErrorCode('403', 'Forbidden');
			$response->sendError('Access denied.', empty($reason) ? [] : 'Account has been suspended: ' . $reason);
		}
	}

	/**
	 * Get what we tell people about how a user is linked to an SSO provider.
	 *
	 * @param $user User
	 * @return Array of information, or NULL if they are not linked.
	 */
	function getSSOInfo($user) {
		if (!$user->isLinked()) { return NULL; }

		$identity = $user->getIdentity();
		$provider = SSO::getProvider($identity->getProvider());

		return ['provider' => $identity->getProvider(),
		        'name' => ($provider !== FALSE) ? $provider['name'] : $identity->getProvider(),
		        'available' => $provider !== FALSE,
		        'stale' => $identity->isStale(),
		        'lastlogin' => $identity->getLastLogin(),
		        'managedpermissions' => SSO::getPermissionManager($user) !== FALSE ? User::getManageablePermissions() : [],
		       ];
	}

	/**
	 * Email a user.
	 *
	 * @param $user User to email.
	 * @param $template Template to use.
	 * @param $reason Description of what this email is for.
	 * @param $vars (Optional) Extra variables for the template.
	 * @param $email (Optional) Send it here instead of to their current address.
	 */
	function sendUserMail($user, $template, $reason, $vars = [], $email = NULL) {
		$te = TemplateEngine::get();
		$te->setVar('user', $user);
		foreach ($vars as $k => $v) { $te->setVar($k, $v); }

		[$subject, $message, $htmlmessage] = templateToMail($te, $template);
		EventQueue::get()->publish('mail.send', [$email ?? $user->getEmail(), $subject, $message, $htmlmessage, $reason]);
	}

	/**
	 * Send a user a link that lets them set a new password.
	 *
	 * @param $user User to send it to.
	 */
	function sendPasswordReset($user) {
		$user->setPasswordResetCode()->save();

		EventQueue::get()->publish('user.forgotpassword.requested', [$user->getID()]);
		sendUserMail($user, 'forgotpassword.tpl', 'Forgot password request');
	}
