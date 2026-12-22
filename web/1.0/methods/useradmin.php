<?php

	use shanemcc\phpdb\ValidationFailed;

	class UserAdmin extends RouterMethod {
		public function check() {
			$user = $this->getContextKey('user');
			if ($user == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}
		}

		protected function getUserFromParam($userid) {
			$userid = ($userid == 'self') ? $this->getContextKey('user')->getID() : $userid;

			$user = User::load($this->getContextKey('db'), $userid);
			if ($user === FALSE) {
				$this->getContextKey('response')->sendError('Unknown userid: ' . $userid);
			}

			return $user;
		}

		protected function getKeyFromParam($userid, $keyid) {
			$userid = ($userid == 'self') ? $this->getContextKey('user')->getID() : $userid;
			$key = APIKey::loadFromUserKey($this->getContextKey('db'), $userid, $keyid);
			if ($key === FALSE) {
				$this->getContextKey('response')->sendError('Unknown apikey: ' . $keyid);
			}

			return $key;
		}

		protected function get2FAKeyFromParam($userid, $secretid) {
			$userid = ($userid == 'self') ? $this->getContextKey('user')->getID() : $userid;
			$key = TwoFactorKey::loadFromUserKey($this->getContextKey('db'), $userid, $secretid);
			if ($key === FALSE) {
				$this->getContextKey('response')->sendError('Unknown 2fakey: ' . $secretid);
			} else if ($key->isInternal()) {
				$this->getContextKey('response')->sendError('Unknown 2fakey: ' . $secretid);
			}

			return $key;
		}

		protected function get2FADeviceFromParam($userid, $id) {
			$userid = ($userid == 'self') ? $this->getContextKey('user')->getID() : $userid;
			$device = TwoFactorDevice::loadFromUserAndID($this->getContextKey('db'), $userid, $id);
			if ($device === FALSE) {
				$this->getContextKey('response')->sendError('Unknown 2fadevice: ' . $id);
			}

			return $device;
		}

		protected function getCustomDataFromParam($userid, $key, $allowInvalid = false) {
			$userid = ($userid == 'self') ? $this->getContextKey('user')->getID() : $userid;
			$customdata = UserCustomData::loadFromUserKey($this->getContextKey('db'), $userid, $key);
			if ($customdata === FALSE && !$allowInvalid) {
				$this->getContextKey('response')->sendError('Unknown custom data: ' . $key);
			}

			return $customdata;
		}

		protected function getUserData($user) {
			if ($user === FALSE) {
				$this->getContextKey('response')->sendError('Unknown User.');
			} else {
				$u = $user->toArray();
				unset($u['password']);
				unset($u['verifycode']);
				if (!$user->isDisabled()) { unset($u['disabledreason']); }

				if (getSystemRegisterRequireTerms()) {
					$u['termstime'] = $u['acceptterms'];
					$u['acceptterms'] = $u['acceptterms'] > getSystemMinimumTermsTime();
				} else {
					unset($u['acceptterms']);
				}

				if (!($user instanceof DomainKeyUser)) {
					$sso = getSSOInfo($user);
					if ($sso !== NULL) { $u['sso'] = $sso; }

					$u['customdata'] = [];

					$ui = UserCustomData::loadFromUserKey($this->getContextKey('db'), $user->getID());
					if ($ui !== false) {
						foreach ($ui as $d) {
							$u['customdata'][$d->getKey()] = $d->getValue();
						}
					}
				}

				$this->getContextKey('response')->data($u);
				return true;
			}
		}

		protected function listUsers() {
			if ($this->checkPermissions(['manage_users'], true)) {
				if ($this->hasContextKey('key') && !$this->getContextKey('key')->getAdminFeatures()) {
					$this->getContextKey('response')->sendError('Admin features not permitted with this key.');
				}
				$users = User::find($this->getContextKey('db'), []);
			} else {
				$users = [$this->getContextKey('user')];
			}

			$list = [];
			foreach ($users as $user) {
				$u = $user->toArray();
				unset($u['password']);
				unset($u['verifycode']);
				if ($user->isUnVerified()) {
					$u['unverified'] = true;
				} else if ($user->isPendingPasswordReset()) {
					$u['pendingreset'] = true;
				}
				if (getSystemRegisterRequireTerms()) {
					$u['termstime'] = $u['acceptterms'];
					$u['acceptterms'] = $u['acceptterms'] > getSystemMinimumTermsTime();
				} else {
					unset($u['acceptterms']);
				}
				$sso = getSSOInfo($user);
				if ($sso !== NULL) { $u['sso'] = $sso; }
				$list[] = $u;
			}
			$this->getContextKey('response')->data($list);
			return true;
		}

		protected function createUser() {
			$user = new User($this->getContextKey('db'));
			return $this->updateUser($user, true);
		}

		protected function doUserAcceptTerms($user) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			if (isset($data['data']['acceptterms']) && parseBool($data['data']['acceptterms'])) {
				$acceptTime = time();
				$user->setAcceptTerms($acceptTime)->save();
				EventQueue::get()->publish('user.terms.accepted', [$user->getID(), $acceptTime]);
				$this->getContextKey('response')->data(['acceptterms' => 'Terms accepted.']);

				return TRUE;
			/* } else if (isset($data['data']['acceptterms']) && !parseBool($data['data']['acceptterms'])) {
				$user->setAcceptTerms(-1)->save();
				$this->getContextKey('response')->data(['acceptterms' => 'Terms unaccepted.']);

				return TRUE; */
			}

			$this->getContextKey('response')->sendError('Missing Data: acceptterms');
		}

		protected function updateUser($user, $isCreate = false) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			if ($user !== FALSE) {
				$oldPass = $user->getRawPassword();
				$oldEmail = $user->getEmail();
				$oldName = $user->getRealName();
				$oldUserState = $user->toArray();
				unset($oldUserState['password']);
				unset($oldUserState['verifycode']);
				$this->doUpdateUser($user, $data['data']);
				$newPass = $user->getRawPassword();
				$newEmail = $user->getEmail();
				$newName = $user->getRealName();

				// Admins can bypass the blocks.
				$isAdminEdit = $this->hasContextKey('impersonator') || $this->checkPermissions(['manage_users'], true);

				if (!$isAdminEdit) {
					if ($this->hasContextKey('key') && !$this->getContextKey('key')->getAdminFeatures()) {
						$this->getContextKey('response')->sendError('Admin features not permitted with this key.');
					}

					if ($newName != $oldName) {
						foreach (BlockRegex::find($this->getContextKey('db'), ['signup_name' => 'true']) as $br) {
							if ($br->matches($user->getRealName())) {
								$this->getContextKey('response')->sendError('This name has been blocked from being used.');
							}
						}
					}

					if ($newEmail != $oldEmail) {
						foreach (BlockRegex::find($this->getContextKey('db'), ['signup_email' => 'true']) as $br) {
							if ($br->matches($user->getEmail())) {
								$this->getContextKey('response')->sendError('This email address has been blocked from being used.');
							}
						}
					}
				}

				$sendWelcome = false;
				if ($isCreate) {
					$user->setAcceptTerms(-1);

					// Set default permissions.
					foreach (getSystemRegisterPermissions() as $permission) {
						$permission = trim($permission);
						if (!empty($permission)) {
							$user->setPermission($permission, true);
						}
					}

					if (isset($data['data']['sendWelcome']) && parseBool($data['data']['sendWelcome'])) {
						$sendWelcome = true;
						$user->setVerifyCode(genUUID());
						$user->setRawPassword('-');
						$user->setDisabled(true);
						$user->setDisabledReason("Email address has not yet been verified.");
					}
				}

				try {
					$user->validate();
				} catch (ValidationFailed $ex) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating user.', $ex->getMessage());
					} else {
						$this->getContextKey('response')->sendError('Error updating user: ' . $user->getID(), $ex->getMessage());
					}
				}

				$u = $user->toArray();

				if (!($user instanceof DomainKeyUser)) {
					$u['customdata'] = [];

					$ui = UserCustomData::loadFromUserKey($this->getContextKey('db'), $user->getID());
					if ($ui !== false) {
						foreach ($ui as $d) {
							$u['customdata'][$d->getKey()] = $d->getValue();
						}
					}
				}

				unset($u['password']);
				unset($u['verifycode']);
				if (!$user->isDisabled()) { unset($u['disabledreason']); }
				$u['updated'] = $user->save();
				$u['id'] = $user->getID();
				if (!$u['updated']) {
					if ($isCreate) {
						$reason = $user->getLastError()[2];
						if (preg_match('#.*Duplicate entry.*users_email_unique.*#', $reason)) {
							$this->getContextKey('response')->sendError('Error creating user', 'Email address already exists.');
						} else {
							$this->getContextKey('response')->sendError('Unknown error creating user.');
						}
					} else {
						$this->getContextKey('response')->sendError('Error updating user: ' . $user->getID());
					}
				} else {
					if (!$isCreate) {
						$newUserState = $user->toArray();
						unset($newUserState['password']);
						unset($newUserState['verifycode']);
						EventQueue::get()->publish('user.updated', [$user->getID(), json_encode($oldUserState), json_encode($newUserState)]);
					}

					if (!$isCreate && !$this->hasContextKey('impersonator')) {
						if ($newEmail != $oldEmail && !empty($oldEmail)) {
							$te = TemplateEngine::get();
							$te->setVar('user', $user);
							[$subject, $message, $htmlmessage] = templateToMail($te, 'emailchanged.tpl');
							EventQueue::get()->publish('mail.send', [$oldEmail, $subject, $message, $htmlmessage, 'Email change notification']);
						}

						if ($newPass != $oldPass && !empty($oldPass)) {
							$te = TemplateEngine::get();
							$te->setVar('user', $user);
							[$subject, $message, $htmlmessage] = templateToMail($te, 'passwordchanged.tpl');
							EventQueue::get()->publish('mail.send', [$user->getEmail(), $subject, $message, $htmlmessage, 'Password change notification']);
						}
					} else if ($isCreate) {
						EventQueue::get()->publish('user.new', [$user->getID()]);

						if ($sendWelcome) {
							$te = TemplateEngine::get();
							$te->setVar('user', $user);
							[$subject, $message, $htmlmessage] = templateToMail($te, 'register.tpl');
							EventQueue::get()->publish('mail.send', [$user->getEmail(), $subject, $message, $htmlmessage, 'Welcome email']);
						}
					}

					$this->getContextKey('response')->data($u);
				}

				return TRUE;
			}

			return FALSE;
		}

		private function doUpdateUser($user, $data) {
			$keys = array('email' => 'setEmail',
			              'realname' => 'setRealName',
			              'password' => 'setPassword',
			              'avatar' => 'setAvatar',
			             );

			// Can this user disable/enable user accounts?
			if ($this->checkPermissions(['manage_users'], true)) {
				if ($this->hasContextKey('key') && !$this->getContextKey('key')->getAdminFeatures()) {
					$this->getContextKey('response')->sendError('Admin features not permitted with this key.');
				}

				// Don't allow disabling own account.
				if ($this->getContextKey('user')->getID() !== $user->getID()) {
					$keys['disabled'] = 'setDisabled';
					$keys['disabledreason'] = 'setDisabledReason';
				}
			} else {
				// If this user doesn't have manage_users, but does have
				// admin_managed_user, then they can't change some details.
				if ($this->checkPermissions(['admin_managed_user'], true)) {
					unset($keys['email']);
					unset($keys['password']);
				}
			}

			// Nobody can change these for a linked user. They don't have a
			// password, and their email address comes from their SSO provider.
			if ($user->isLinked()) {
				unset($keys['email']);
				unset($keys['password']);
			}

			foreach ($keys as $k => $f) {
				if (array_key_exists($k, $data)) {
					$user->$f($data[$k]);
				}
			}

			// Can this user set permissions?
			// Never allow permission changes while impersonating.
			if (isset($data['permissions']) && !$this->hasContextKey('impersonator') && $this->checkPermissions(['manage_permissions'], true)) {
				$oldPermissions = $user->getPermissions();

				// Set requested permissions.
				foreach ($data['permissions'] as $permission => $value) {
					$user->setPermission($permission, $value);
				}

				// Don't allow users to remove their own ability to edit permissions
				// or view the audit log.
				if ($this->getContextKey('user')->getID() == $user->getID()) {
					foreach (['manage_permissions', 'manage_users', 'system_audit_log'] as $p) {
						if ($oldPermissions[$p] === true) {
							$user->setPermission($p, true);
						}
					}
				}

				// system_audit_log can only be granted by someone who already
				// has it, unless no one has it yet (bootstrap).
				if ($user->getPermission('system_audit_log') && !($oldPermissions['system_audit_log'] ?? false)) {
					$actingUser = $this->getContextKey('user');
					if (!$actingUser->getPermission('system_audit_log')) {
						if (User::anyUserHasPermission($this->getContextKey('db'), 'system_audit_log')) {
							$user->setPermission('system_audit_log', false);
						}
					}
				}

				// If an SSO provider is in charge of what permissions they
				// have, then anything we change would only get changed back.
				$provider = SSO::getPermissionManager($user);
				if ($provider !== FALSE) {
					foreach (User::getManageablePermissions() as $p) {
						if ($user->getPermission($p) !== ($oldPermissions[$p] ?? false)) {
							$this->getContextKey('response')->sendError('Permissions for this user are managed by ' . $provider['name'] . '.', 'Unable to change permission: ' . $p);
						}
					}
				}
			}

			// Handle userdata if appropriate.
			if (array_key_exists('customdata', $data) && !($user instanceof DomainKeyUser)) {
				$uid = $user->getID();
				foreach ($data['customdata'] as $key => $value) {
					$ucd = UserCustomData::loadFromUserKey($this->getContextKey('db'), $uid, $key);
					if ($ucd == false) {
						if (empty($value)) { continue; } // No point continuing

						$oldValue = null;
						$ucd = (new UserCustomData($this->getContextKey('db')))->setUserID($uid)->setKey($key);
					} else {
						$oldValue = $ucd->getValue();
					}
					if (empty($value)) {
						$ucd->delete();
						EventQueue::get()->publish('user.customdata.deleted', [$uid, $key]);
					} else if ($value !== $oldValue) {
						$ucd->setValue($value)->save();
						EventQueue::get()->publish('user.customdata.updated', [$uid, $key, $oldValue, $value]);
					}
				}
			}

			return $user;
		}

		public function deleteUser($user, $confirmCode = '', $twoFactorCode = '') {
			if ($this->getContextKey('user')->getID() === $user->getID()) {
				if (!getSystemAllowSelfDelete()) {
					$this->getContextKey('response')->sendError('You can not delete yourself.');
				}

				$baseCode = 'DeleteConfirmCode_' . crc32(json_encode($user->toArray()));
				$wantedCode = base_convert(crc32($baseCode . '_' . floor((time()) / 60)), 10, 16);
				$previousCode = base_convert(crc32($baseCode . '_' . floor((time() - 60) / 60)), 10, 16);

				$possibleKeys = TwoFactorKey::getSearch($this->getContextKey('db'))->where('user_id', $user->getID())->where('active', 'true')->find('key');

				// Only keys that could be used to log in count, not ones that
				// have expired or been used up.
				$keys = [];
				foreach ($possibleKeys as $key) { if ($key->isUsableKey($user)) { $keys[] = $key; } }

				if (empty($confirmCode)) {
					$this->getContextKey('response')->set('pending', 'You need to provide a confirmation code to delete yourself.');
					$this->getContextKey('response')->set('confirmCode', $wantedCode);
					$this->getContextKey('response')->set('twofactor', count($keys) > 0);
					$hasCodeKey = false;
					foreach ($keys as $key) { if ($key->isCode()) { $hasCodeKey = true; } }
					$this->getContextKey('response')->set('twofactorcode', $hasCodeKey);
					$this->getContextKey('response')->set('webauthn', count(WebAuthn::getUsableKeys($this->getContextKey('db'), $user)) > 0);
					$this->getContextKey('response')->send();

					return;
				} else if ($confirmCode != $wantedCode && $confirmCode != $previousCode) {
					$this->getContextKey('response')->sendError('Incorrect confirm code');
				} else {
					// Code is valid, check for 2FA...
					$valid = true;
					if (count($keys) > 0) {
						$valid = false;
						$data = $this->getContextKey('data');
						if (isset($data['data']['webauthn'])) {
							// Response to a challenge from /session/webauthn/challenge
							$valid = WebAuthn::checkChallengeResponse($this->getContextKey('db'), 'delete', $user, $data['data']['webauthn']) !== FALSE;
						} else if ($twoFactorCode !== NULL) {
							foreach ($keys as $key) {
								if ($key->verify($twoFactorCode, 1)) {
									$valid = true;
								}
							}
						}
					}

					if (!$valid) {
						$this->getContextKey('response')->sendError('You must provide a valid 2FA code');
					}
				}
			}

			$userEmail = $user->getEmail();
			$deleted = $user->delete();
			if ($deleted) {
				EventQueue::get()->publish('user.deleted', [$user->getID(), $userEmail]);
			}
			$this->getContextKey('response')->data(['deleted' => $deleted]);
			return TRUE;
		}

		protected function getAPIKeys($user) {
			$keys = APIKey::getSearch($this->getContextKey('db'))->where('user_id', $user->getID())->find('apikey');

			$result = [];
			foreach ($keys as $k => $v) {
				$result[$k] = $v->toArray();
				unset($result[$k]['id']);
				unset($result[$k]['user_id']);
				unset($result[$k]['apikey']);
				$result[$k]['maskedkey'] = $v->getKey(true);
			}

			$this->getContextKey('response')->data($result);

			return TRUE;
		}

		protected function getAPIKey($user, $key) {
			$k = $key->toArray();
			unset($k['id']);
			unset($k['user_id']);
			unset($k['apikey']);
			$k['maskedkey'] = $key->getKey(true);

			$this->getContextKey('response')->data($k);

			return TRUE;
		}

		protected function createAPIKey($user) {
			$key = (new APIKey($this->getContextKey('db')))->setKey(TRUE)->setUserID($user->getID())->setCreated(time());
			return $this->updateAPIKey($user, $key, true);
		}

		protected function updateAPIKey($user, $key, $isCreate = false) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			if ($this->getContextKey('key') instanceof APIKey && $key->getID() == $this->getContextKey('key')->getID()) {
				$this->getContextKey('response')->sendError('API Keys can not modify themselves.');
			}

			if ($key !== FALSE) {
				$oldKeyState = null;
				if (!$isCreate) {
					$oldKeyState = $key->toArray();
					unset($oldKeyState['id']);
					unset($oldKeyState['user_id']);
					unset($oldKeyState['apikey']);
					$oldKeyState['maskedkey'] = $key->getKey(true);
				}

				$this->doUpdateKey($key, $data['data']);

				try {
					$key->validate();
				} catch (ValidationFailed $ex) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating key.', $ex->getMessage());
					} else {
						$this->getContextKey('response')->sendError('Error updating key: ' . $key->getKey(), $ex->getMessage());
					}
				}

				$k = $key->toArray();
				unset($k['id']);
				unset($k['user_id']);
				unset($k['apikey']);
				$k['maskedkey'] = $key->getKey(true);
				$k['updated'] = $key->save();
				$sendMail = false;
				if (!$k['updated']) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating key.', $ex->getMessage());
					} else {
						$this->getContextKey('response')->sendError('Error updating key: ' . $key->getKey(), $ex->getMessage());
					}
				} else if ($isCreate) {
					EventQueue::get()->publish('apikey.created', [$user->getID(), $key->getKey(true)]);
					$this->getContextKey('response')->data([$key->getKey() => $k]);
					$sendMail = true;
				} else {
					EventQueue::get()->publish('apikey.updated', [$user->getID(), $key->getKey(true), json_encode($oldKeyState), json_encode($k)]);
					$this->getContextKey('response')->data($k);
					$sendMail = true;
				}

				if ($sendMail) {
					$te = TemplateEngine::get();
					$te->setVar('user', $user);
					$te->setVar('apikey', $key);
					$template = $isCreate ? 'apikey/create.tpl' : 'apikey/update.tpl';
					[$subject, $message, $htmlmessage] = templateToMail($te, $template);
					EventQueue::get()->publish('mail.send', [$user->getEmail(), $subject, $message, $htmlmessage, 'API key ' . ($isCreate ? 'created' : 'updated')]);
				}

				return TRUE;

			}
		}

		private function doUpdateKey($key, $data) {
			$keys = array('description' => 'setDescription',
			              'domains_read' => 'setDomainRead',
			              'domains_write' => 'setDomainWrite',
			              'recordregex' => 'setRecordRegex',
			              'user_read' => 'setUserRead',
			              'user_write' => 'setUserWrite',
			              'admin_features' => 'setAdminFeatures',
			             );

			foreach ($keys as $k => $f) {
				if (array_key_exists($k, $data)) {
					$key->$f($data[$k]);
				}
			}

			return $key;
		}

		protected function deleteAPIKey($user, $key) {
			$maskedKey = $key->getKey(true);
			$deleted = $key->delete();
			$this->getContextKey('response')->data(['deleted' => $deleted]);

			if ($deleted) {
				EventQueue::get()->publish('apikey.deleted', [$user->getID(), $maskedKey]);
			}

			$te = TemplateEngine::get();
			$te->setVar('user', $user);
			$te->setVar('apikey', $key);
			$template = 'apikey/delete.tpl';
			[$subject, $message, $htmlmessage] = templateToMail($te, $template);
			EventQueue::get()->publish('mail.send', [$user->getEmail(), $subject, $message, $htmlmessage, 'API key deleted']);

			return TRUE;
		}

		protected function get2FAKeys($user) {
			$this->removeExpired2FAKeys($user);

			$keys = TwoFactorKey::getSearch($this->getContextKey('db'))->where('user_id', $user->getID())->find('id');

			$result = [];
			foreach ($keys as $k => $v) {
				if ($v->isInternal()) { continue; }

				$result[$k] = $v->toArray();
				unset($result[$k]['id']);
				unset($result[$k]['user_id']);
				unset($result[$k]['internal']);
				unset($result[$k]['internaldata']);
				if ($v->isActive()) {
					unset($result[$k]['key']);
				}
				$result[$k]['usable'] = parseBool($v->isUsableKey($user));
				$result[$k]['active'] = parseBool($result[$k]['active']);
				$result[$k]['onetime'] = parseBool($result[$k]['onetime']);
			}

			$this->getContextKey('response')->data($result);

			return TRUE;
		}

		protected function get2FADevices($user) {
			$devices = TwoFactorDevice::getSearch($this->getContextKey('db'))->where('user_id', $user->getID())->find('id');

			$result = [];
			foreach ($devices as $k => $v) {
				if ($v->getCreated() > time() - (60 * 60 * 24 * 30)) {
					$result[$k] = $v->toArray();
					if ($this->hasContextKey('device') && $result[$k]['id'] == $this->getContextKey('device')->getID()) {
						$result[$k]['current'] = true;
					}
					unset($result[$k]['deviceid']);
					unset($result[$k]['id']);
					unset($result[$k]['user_id']);
				}
			}

			$this->getContextKey('response')->data($result);

			return TRUE;
		}

		protected function get2FAKey($user, $key) {
			$k = $key->toArray();
			unset($k['user_id']);
			unset($k['internal']);
			unset($k['internaldata']);
			if ($key->isActive()) {
				unset($k['key']);
			}
			$k['usable'] = $key->isUsableKey($user);
			$k['active'] = parseBool($k['active']);
			$k['onetime'] = parseBool($k['onetime']);

			$this->getContextKey('response')->data($k);

			return TRUE;
		}

		/**
		 * Security keys and passkeys are login credentials that only need
		 * a browser to create, so they can only be registered by the user
		 * themselves, in person. Not by API Keys or by admins.
		 *
		 * @param $user User the key is for.
		 */
		private function checkCanRegisterWebAuthn($user) {
			$inPerson = !$this->hasContextKey('key') && !$this->hasContextKey('domainkey') && !$this->hasContextKey('impersonator');

			if (!$inPerson || $this->getContextKey('user')->getID() !== $user->getID()) {
				$this->getContextKey('response')->sendError('Keys of this type can only be added by the user themselves.');
			}
		}

		/**
		 * Remove any security keys or passkeys that were never verified
		 * before their challenge expired.
		 *
		 * @param $user User to remove keys for.
		 */
		private function removeExpired2FAKeys($user) {
			$keys = TwoFactorKey::getSearch($this->getContextKey('db'))->where('user_id', $user->getID())->where('active', 'false')->find();

			foreach ($keys ?: [] as $key) {
				if ($key->isExpiredWebAuthnRegistration()) {
					$this->doDelete2FAKey($user, $key, true);
				}
			}
		}

		private function send2FAKeyMail($user, $key, $template, $reason) {
			$te = TemplateEngine::get();
			$te->setVar('user', $user);
			$te->setVar('twofactorkey', $key);
			[$subject, $message, $htmlmessage] = templateToMail($te, $template);
			EventQueue::get()->publish('mail.send', [$user->getEmail(), $subject, $message, $htmlmessage, $reason]);
		}

		/**
		 * Linked users can't use 2FA keys, so don't let them have any new ones
		 * that would then start working if they were ever unlinked.
		 */
		private function checkCanAdd2FAKey($user) {
			if ($user->isLinked()) {
				$this->getContextKey('response')->sendError('2FA keys can not be added to users who log in with SSO.');
			}
		}

		protected function create2FAKey($user) {
			$this->checkCanAdd2FAKey($user);

			$key = (new TwoFactorKey($this->getContextKey('db')))->setUserID($user->getID())->setCreated(time());

			$data = $this->getContextKey('data');
			if (isset($data['data']['type'])) {
				$key->setType($data['data']['type']);
			}

			if (isset($data['data']['onetime'])) {
				$key->setOneTime($data['data']['onetime']);
			}

			foreach ($key->getRequiredPermissionsForType() as $perm) {
				if (!$user->getPermission($perm)) {
					$this->getContextKey('response')->sendError('Error creating key: Missing permission "' . $perm . '"');
				}
			}

			if ($key->isWebAuthn()) {
				if ($key->isOneTime()) {
					$this->getContextKey('response')->sendError('Error creating key: Keys of this type can not be one time.');
				}

				$this->checkCanRegisterWebAuthn($user);
				$this->removeExpired2FAKeys($user);
			}

			try {
				$key->setKey(TRUE);
			} catch (TwoFactorKeyAutoValueException $e) {
				try {
					$data['data']['email'] = $user->getEmail();
					$key->setKey($data['data']);
				} catch (Exception $e) {
					$this->getContextKey('response')->sendError($e->getMessage());
				}
			}

			return $this->update2FAKey($user, $key, true);
		}

		protected function update2FAKey($user, $key, $isCreate = false) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			if ($key !== FALSE) {
				$old2FAState = null;
				if (!$isCreate) {
					$old2FAState = $key->toArray();
					unset($old2FAState['user_id']);
					unset($old2FAState['key']);
					unset($old2FAState['internal']);
					unset($old2FAState['internaldata']);
				}

				$this->doUpdate2FAKey($key, $data['data']);

				try {
					$key->validate();
				} catch (ValidationFailed $ex) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating key: ', $ex->getMessage());
					} else {
						$this->getContextKey('response')->sendError('Error updating key: ' . $key->getKey(), $ex->getMessage());
					}
				}

				$k = $key->toArray();
				unset($k['user_id']);
				if ($key->isActive()) {
					unset($k['key']);
				}
				unset($k['internal']);
				unset($k['internaldata']);
				$k['active'] = parseBool($k['active']);
				$k['onetime'] = parseBool($k['onetime']);

				$k['updated'] = $key->save();
				$k['id'] = $key->getID();

				if (!$k['updated']) {
					if ($isCreate) {
						$reason = $user->getLastError()[2];
						if (preg_match('#.*Duplicate entry.*twofactorkeys_apikey_user.*#', $reason)) {
							$this->getContextKey('response')->sendError('Error creating key', 'Identical key already exists...');
						} else {
							$this->getContextKey('response')->sendError('Error creating key.');
						}
					} else {
						$this->getContextKey('response')->sendError('Error updating key.');
					}
				} else {
					if ($isCreate && $key->isWebAuthn()) {
						// What the client needs to give to
						// navigator.credentials.create() to be able to
						// verify this key.
						$k['options'] = WebAuthn::optionsToArray($key->getWebAuthnRegistrationOptions($user));
					}
					$this->getContextKey('response')->data($k);
				}

				if ($isCreate) {
					$keyInfo = $key->toArray();
					unset($keyInfo['user_id']);
					unset($keyInfo['key']);
					unset($keyInfo['internal']);
					unset($keyInfo['internaldata']);
					EventQueue::get()->publish('2fa.created', [$user->getID(), $key->getID(), json_encode($keyInfo)]);
					// Security keys and passkeys don't exist in any useful
					// way until verified, so we send the mail then.
					if (!$key->isWebAuthn()) {
						$this->send2FAKeyMail($user, $key, '2fakey/create.tpl', '2FA key created');
					}
				} else {
					$new2FAState = $key->toArray();
					unset($new2FAState['user_id']);
					unset($new2FAState['key']);
					unset($new2FAState['internal']);
					unset($new2FAState['internaldata']);
					EventQueue::get()->publish('2fa.updated', [$user->getID(), $key->getID(), json_encode($old2FAState), json_encode($new2FAState)]);
					// Doesn't make sense to send this mail, as only the
					// description can change, we won't show the 2FA Secret in
					// the mails...
				}

				return TRUE;

			}
		}

		private function doUpdate2FAKey($key, $data) {
			$keys = array('description' => 'setDescription',
			             );

			foreach ($keys as $k => $f) {
				if (array_key_exists($k, $data)) {
					$key->$f($data[$k]);
				}
			}

			return $key;
		}

		protected function verify2FAKey($user, $key) {
			global $config;

			$this->checkCanAdd2FAKey($user);

			if ($key->isWebAuthn()) {
				return $this->verifyWebAuthn2FAKey($user, $key);
			}

			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data']) || !isset($data['data']['code'])) {
				$this->getContextKey('response')->sendError('No code provided for verification.');
			}

			foreach ($key->getRequiredPermissionsForType() as $perm) {
				if (!$user->getPermission($perm)) {
					$this->getContextKey('response')->sendError('Error verifying key: Missing permission "' . $perm . '"');
				}
			}

			if ($key->isPush()) {
				$this->getContextKey('response')->setHeader('info', 'Key will be verified in the background.');

				// Fire off a key-validation hook.
				EventQueue::get()->publish('2fa.push.verify', [$key->getID(), 'Key verification on ' . $config['sitename']]);

				return TRUE;
			} else if (!$key->isPush() && !$key->verify($data['data']['code'], 1)) {
				$this->getContextKey('response')->sendError('Invalid code provided for verification.');
			}

			// Activate the key once verified.
			$key->setActive(true);
			if (!$key->isOneTime()) { $key->setLastUsed(time()); }
			$key->save();

			EventQueue::get()->publish('2fa.verified', [$user->getID(), $key->getID()]);

			$this->getContextKey('response')->data(['success' => 'Valid code provided.']);

			return TRUE;
		}

		private function verifyWebAuthn2FAKey($user, $key) {
			$this->checkCanRegisterWebAuthn($user);

			$data = $this->getContextKey('data');
			if (!isset($data['data']['attestation']) || !is_array($data['data']['attestation'])) {
				$this->getContextKey('response')->sendError('No attestation provided for verification.');
			}

			if ($key->isActive()) {
				$this->getContextKey('response')->sendError('Key has already been verified.');
			}

			// This also activates the key if it is valid.
			try {
				$key->verifyWebAuthnRegistration($user, $data['data']['attestation']);
			} catch (Throwable $ex) {
				$this->getContextKey('response')->sendError('Invalid attestation provided for verification.', $ex->getMessage());
			}

			EventQueue::get()->publish('2fa.verified', [$user->getID(), $key->getID()]);
			$this->send2FAKeyMail($user, $key, '2fakey/create.tpl', '2FA key created');

			$this->getContextKey('response')->data(['success' => 'Valid attestation provided.']);

			return TRUE;
		}

		/**
		 * Delete a 2FA key, and let everything else know if we did.
		 *
		 * @param $user User the key belongs to.
		 * @param $key Key to delete.
		 * @param $pendingOnly Only delete the key if it has still not been
		 *                     verified by the time we come to delete it.
		 * @return True if the key was deleted.
		 */
		private function doDelete2FAKey($user, $key, $pendingOnly = false) {
			$keyID = $key->getID();
			$keyInfo = $key->toArray();
			unset($keyInfo['user_id']);
			unset($keyInfo['key']);
			unset($keyInfo['internal']);
			unset($keyInfo['internaldata']);
			$deleted = $pendingOnly ? $key->deleteIfPending() : $key->delete();

			if ($deleted) {
				EventQueue::get()->publish('2fa.deleted', [$user->getID(), $keyID, json_encode($keyInfo)]);
			}

			return $deleted;
		}

		protected function delete2FAKey($user, $key) {
			// Lets a client tidy up after a key that it failed to verify,
			// without removing it if it turns out that it actually did.
			$data = $this->getContextKey('data');
			$pendingOnly = isset($data['data']['pendingonly']) && parseBool($data['data']['pendingonly']);

			$deleted = $this->doDelete2FAKey($user, $key, $pendingOnly);
			if ($pendingOnly && !$deleted) {
				$this->getContextKey('response')->sendError('Key has been verified.');
			}
			$this->getContextKey('response')->data(['deleted' => $deleted]);

			// We never told the user about security keys or passkeys that
			// were not verified, so don't tell them that they have gone.
			if (!$key->isWebAuthn() || $key->isActive()) {
				$this->send2FAKeyMail($user, $key, '2fakey/delete.tpl', '2FA key deleted');
			}

			return TRUE;
		}

		protected function delete2FADevice($user, $device) {
			$deviceID = $device->getID();
			$deleted = $device->delete();
			if ($deleted) {
				EventQueue::get()->publish('2fa.device.deleted', [$user->getID(), $deviceID]);
			}
			$this->getContextKey('response')->data(['deleted' => $deleted]);

			return TRUE;
		}

		protected function getCustomDataList($user) {
			$customdatas = UserCustomData::getSearch($this->getContextKey('db'))->where('user_id', $user->getID())->find('id');

			$result = [];
			foreach ($customdatas as $v) {
				$k = $v->getKey();
				$result[$k] = $v->getValue();
			}

			$this->getContextKey('response')->data($result);

			return TRUE;
		}

		protected function getCustomData($user, $customdata) {
			$k = $customdata->toArray();
			unset($k['user_id']);
			unset($k['id']);

			$this->getContextKey('response')->data($k);

			return TRUE;
		}

		protected function createCustomData($user, $key) {
			$customdata = (new UserCustomData($this->getContextKey('db')))->setKey($key)->setUserID($user->getID());
			return $this->updateCustomData($user, $customdata, true);
		}

		protected function updateCustomData($user, $customdata, $isCreate = false) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			if ($customdata !== FALSE) {
				$oldValue = $isCreate ? null : $customdata->getValue();
				$this->doUpdateCustomData($customdata, $data['data']);

				if (!$isCreate && $customdata->getValue() === $oldValue) {
					$k = $customdata->toArray();
					unset($k['user_id']);
					unset($k['id']);
					$this->getContextKey('response')->data($k);
					return TRUE;
				}

				try {
					$customdata->validate();
				} catch (ValidationFailed $ex) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating customdata.', $ex->getMessage());
					} else {
						$this->getContextKey('response')->sendError('Error updating customdata: ' . $customdata->getKey(), $ex->getMessage());
					}
				}

				$k = $customdata->toArray();
				unset($k['user_id']);
				unset($k['id']);
				$k['updated'] = $customdata->save();
				if (!$k['updated']) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating customdata.', $ex->getMessage());
					} else {
						$this->getContextKey('response')->sendError('Error updating customdata: ' . $customdata->getKey(), $ex->getMessage());
					}
				} else {
					EventQueue::get()->publish('user.customdata.updated', [$user->getID(), $customdata->getKey(), $oldValue, $customdata->getValue()]);
					$this->getContextKey('response')->data($k);
				}

				return TRUE;
			}
		}

		private function doUpdateCustomData($customdata, $data) {
			$keys = array('value' => 'setValue',
			             );

			foreach ($keys as $k => $f) {
				if (array_key_exists($k, $data)) {
					$customdata->$f($data[$k]);
				}
			}

			return $customdata;
		}

		protected function deleteCustomData($user, $customdata) {
			$key = $customdata->getKey();
			$deleted = $customdata->delete();
			if ($deleted) {
				EventQueue::get()->publish('user.customdata.deleted', [$user->getID(), $key]);
			}
			$this->getContextKey('response')->data(['deleted' => $deleted]);
			return TRUE;
		}
	}

	class UserIDUserAdmin extends UserAdmin {
		public function check() {
			parent::check();
			list($userid) = func_get_args();

			$user = $this->getContextKey('user');

			if ($userid != 'self' && $userid != $user->getID()) {
				$this->checkPermissions(['manage_users']);

				if ($this->hasContextKey('key') && !$this->getContextKey('key')->getAdminFeatures()) {
					$this->getContextKey('response')->sendError('Admin features not permitted with this key.');
				}

				$this->requireAdminElevation();
			}
		}
	}

	$router->get('/users', new class extends UserAdmin {
		function run() {
			$this->checkPermissions(['user_read']);

			return $this->listUsers();
		}
	});

	$router->addRoute('(POST)', '/users/([0-9]+)/resendwelcome', new class extends UserAdmin {
		function post($userid) {
			$this->checkPermissions(['manage_users']);
			if ($this->hasContextKey('key') && !$this->getContextKey('key')->getAdminFeatures()) {
				$this->getContextKey('response')->sendError('Admin features not permitted with this key.');
			}
			$this->requireAdminElevation();

			$user = $this->getUserFromParam($userid);

			if (!$user->isUnVerified()) {
				$this->getContextKey('response')->sendError('User has already completed registration.');
			}

			$te = TemplateEngine::get();
			$te->setVar('user', $user);
			[$subject, $message, $htmlmessage] = templateToMail($te, 'register.tpl');
			EventQueue::get()->publish('mail.send', [$user->getEmail(), $subject, $message, $htmlmessage, 'Resend welcome email']);

			$this->getContextKey('response')->data(['success' => 'Registration email resent.']);

			return TRUE;
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/users/(self|[0-9]+)', new class extends UserIDUserAdmin {
		function get($userid) {
			$this->checkPermissions(['user_read']);
			$user = $this->getUserFromParam($userid);

			return $this->getUserData($user);
		}

		function post($userid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);

			return $this->updateUser($user);
		}

		function delete($userid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);

			return $this->deleteUser($user);
		}
	});

	$router->addRoute('POST', '/users/(self|[0-9]+)/acceptterms', new class extends UserIDUserAdmin {
		function post($userid) {
			if (getSystemRegisterRequireTerms()) {
				$this->checkPermissions(['user_write']);
				$user = $this->getUserFromParam($userid);
				if (!$this->hasContextKey('impersonator') && $this->getContextKey('user')->getID() === $user->getID()) {
					return $this->doUserAcceptTerms($user);
				} else {
					$this->getContextKey('response')->sendError('You can not accept the terms on behalf of another user.');
				}
			}

			return FALSE;
		}
	});

	$router->addRoute('DELETE', '/users/(self|[0-9]+)/confirm/([0-9a-z]+)(?:/([0-9a-z]+))?', new class extends UserIDUserAdmin {
		function delete($userid, $confirmCode, $twoFactorCode = '') {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);

			return $this->deleteUser($user, $confirmCode, $twoFactorCode);
		}
	});

	$router->addRoute('DELETE', '/users/(self|[0-9]+)/sso', new class extends UserIDUserAdmin {
		function delete($userid) {
			// This is only for admins, even for their own account.
			$this->checkPermissions(['manage_users']);
			if ($this->hasContextKey('key') && !$this->getContextKey('key')->getAdminFeatures()) {
				$this->getContextKey('response')->sendError('Admin features not permitted with this key.');
			}
			$this->requireAdminElevation();

			$user = $this->getUserFromParam($userid);
			$sso = getSSOInfo($user);
			if ($sso === NULL) {
				$this->getContextKey('response')->sendError('User is not linked to an SSO provider.');
			}

			if (!SSO::unlink($user)) {
				$this->getContextKey('response')->sendError('There was an error unlinking the user.');
			}

			if (!$user->isDisabled()) {
				// Not everyone gets to set their own password.
				$canReset = getSystemLocalLoginEnabled() && !$user->getPermission('admin_managed_user');

				sendUserMail($user, 'sso/unlinked.tpl', 'SSO unlink notification', ['provider' => $sso['name'], 'localLogin' => getSystemLocalLoginEnabled(), 'canReset' => $canReset]);
				if ($canReset) { sendPasswordReset($user); }
			}

			$this->getContextKey('response')->data(['unlinked' => true]);

			return TRUE;
		}
	});

	$router->addRoute('(GET|POST)', '/users/(self|[0-9]+)/keys', new class extends UserIDUserAdmin {
		function get($userid) {
			$this->checkPermissions(['user_read']);
			$user = $this->getUserFromParam($userid);

			return $this->getAPIKeys($user);
		}

		function post($userid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);

			return $this->createAPIKey($user);
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/users/(self|[0-9]+)/keys/([^/]+)', new class extends UserIDUserAdmin {
		function get($userid, $keyid) {
			$this->checkPermissions(['user_read']);
			$user = $this->getUserFromParam($userid);
			$key = $this->getKeyFromParam($userid, $keyid);

			return $this->getAPIKey($user, $key);
		}

		function post($userid, $keyid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);
			$key = $this->getKeyFromParam($userid, $keyid);

			return $this->updateAPIKey($user, $key);
		}

		function delete($userid, $keyid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);
			$key = $this->getKeyFromParam($userid, $keyid);

			return $this->deleteAPIKey($user, $key);
		}
	});

	$router->addRoute('(GET)', '/users/(self|[0-9]+)/2fadevices', new class extends UserIDUserAdmin {
		function get($userid) {
			$this->checkPermissions(['user_read']);
			$user = $this->getUserFromParam($userid);

			return $this->get2FADevices($user);
		}
	});

	$router->addRoute('DELETE', '/users/(self|[0-9]+)/2fadevices/([0-9]+)', new class extends UserIDUserAdmin {
		function delete($userid, $deviceid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);
			$device = $this->get2FADeviceFromParam($userid, $deviceid);

			return $this->delete2FADevice($user, $device);
		}
	});

	$router->addRoute('(GET|POST)', '/users/(self|[0-9]+)/2fa', new class extends UserIDUserAdmin {
		function get($userid) {
			$this->checkPermissions(['user_read']);
			$user = $this->getUserFromParam($userid);

			return $this->get2FAKeys($user);
		}

		function post($userid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);

			return $this->create2FAKey($user);
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/users/(self|[0-9]+)/2fa/([0-9]+)', new class extends UserIDUserAdmin {
		function get($userid, $secretid) {
			$this->checkPermissions(['user_read']);
			$user = $this->getUserFromParam($userid);
			$key = $this->get2FAKeyFromParam($userid, $secretid);

			return $this->get2FAKey($user, $key);
		}

		function post($userid, $secretid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);
			$key = $this->get2FAKeyFromParam($userid, $secretid);

			return $this->update2FAKey($user, $key);
		}

		function delete($userid, $secretid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);
			$key = $this->get2FAKeyFromParam($userid, $secretid);

			return $this->delete2FAKey($user, $key);
		}
	});

	$router->post('/users/(self|[0-9]+)/2fa/([0-9]+)/verify', new class extends UserIDUserAdmin {
		function run($userid, $secretid) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);
			$key = $this->get2FAKeyFromParam($userid, $secretid);

			return $this->verify2FAKey($user, $key);
		}
	});

	$router->addRoute('(GET|POST)', '/users/(self|[0-9]+)/customdata', new class extends UserIDUserAdmin {
		function get($userid) {
			$this->checkPermissions(['user_read']);
			$user = $this->getUserFromParam($userid);

			$this->getContextKey('response')->setHeader('deprecated', true);
			return $this->getCustomDataList($user);
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/users/(self|[0-9]+)/customdata/(.+)', new class extends UserIDUserAdmin {
		function get($userid, $key) {
			$this->checkPermissions(['user_read']);
			$user = $this->getUserFromParam($userid);
			$customdata = $this->getCustomDataFromParam($userid, $key);

			$this->getContextKey('response')->setHeader('deprecated', true);
			return $this->getCustomData($user, $customdata);
		}

		function post($userid, $key) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);
			$customdata = $this->getCustomDataFromParam($userid, $key, true);

			$this->getContextKey('response')->setHeader('deprecated', true);
			return ($customdata === FALSE) ? $this->createCustomData($user, $key) : $this->updateCustomData($user, $customdata);
		}

		function delete($userid, $key) {
			$this->checkPermissions(['user_write']);
			$user = $this->getUserFromParam($userid);
			$customdata = $this->getCustomDataFromParam($userid, $key);

			$this->getContextKey('response')->setHeader('deprecated', true);
			return $this->deleteCustomData($user, $customdata);
		}
	});

	$router->get('/users/(self|[0-9]+)/stats/domains', new class extends UserIDUserAdmin {
		function run($userid) {
			$this->checkPermissions(['domains_read', 'user_read', 'domains_stats']);
			$user = $this->getUserFromParam($userid);

			$time = isset($_REQUEST['time']) && ctype_digit($_REQUEST['time']) ? $_REQUEST['time'] : 3600;
			$type = isset($_REQUEST['type'])? $_REQUEST['type'] : "raw";

			$zones = [];
			$domains = $this->getContextKey('user')->getDomains();
			foreach ($domains as $domain) { $zones[] = $domain->getDomain(); }

			if (empty($zones)) {
				$result = ['stats' => []];
			} else {
				$result = getGlobalQueriesPerZone($type, $time, $zones);
			}
			if ($result !== false) {
				$this->getContextKey('response')->data($result);
				return true;
			}
			return false;
		}
	});

	$router->post('/users/create', new class extends UserAdmin {
		function run() {
			$this->checkPermissions(['manage_users', 'user_write']);
			if ($this->hasContextKey('key') && !$this->getContextKey('key')->getAdminFeatures()) {
				$this->getContextKey('response')->sendError('Admin features not permitted with this key.');
			}
			$this->requireAdminElevation();

			return $this->createUser();
		}
	});
