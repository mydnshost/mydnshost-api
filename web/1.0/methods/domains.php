<?php

	use shanemcc\phpdb\ValidationFailed;
	use shanemcc\phpdb\Search;

	class Domains extends RouterMethod {
		public function isAdminMethod() {
			return $this->getContextKey('Admin Method') === true;
		}

		public function check() {
			if ($this->getContextKey('user') == NULL) {
				throw new RouterMethod_NeedsAuthentication();
			}

			if ($this->isAdminMethod()) {
				if (!$this->checkPermissions(['manage_domains'], true)) {
					throw new RouterMethod_AccessDenied();
				}

				if ($this->hasContextKey('key') && !$this->getContextKey('key')->getAdminFeatures()) {
					throw new RouterMethod_AccessDenied();
				}

				$this->requireAdminElevation();
			}
		}

		/**
		 * Helper function for get()/post()/delete() to get the domain object or
		 * return an error.
		 *
		 * @param $domain Name to look form
		 * @return Domain object or FALSE if no domain provided or found.
		 */
		protected function getDomainFromParam($domain) {
			if (!Domain::validDomainName($domain)) {
				$this->getContextKey('response')->sendError('Invalid domain: ' . $domain);
			}

			$result = FALSE;
			if ($this->isAdminMethod()) {
				$result = Domain::loadFromDomain($this->getContextKey('db'), $domain);
			} else {
				$result = $this->getContextKey('user')->getDomainByName($domain);
			}

			if ($result === FALSE) {
				$this->getContextKey('response')->sendError('Unknown domain: ' . $domain);
			}

			return $result;
		}

		protected function getKeyFromParam($domain, $keyid) {
			$key = DomainKey::loadFromDomainKey($this->getContextKey('db'), $domain->getID(), $keyid);
			if ($key === FALSE) {
				$this->getContextKey('response')->sendError('Unknown domainkey: ' . $keyid);
			}

			return $key;
		}

		protected function getHookFromParam($domain, $hookid) {
			$key = DomainHook::loadFromDomainHookID($this->getContextKey('db'), $domain->getID(), $hookid);
			if ($key === FALSE) {
				$this->getContextKey('response')->sendError('Unknown domain hook: ' . $hookid);
			}

			return $key;
		}

		/**
		 * Helper function for get()/post()/delete() to get the record object or
		 * return an error.
		 *
		 * @param $domain Domain object to search under.
		 * @param $recordid Record ID to look for
		 * @return Domain object or FALSE if no domain provided or found.
		 */
		protected function getRecordFromParam($domain, $recordid) {
			$record = $domain !== FALSE ? $domain->getRecord($recordid) : FALSE;
			if ($record === FALSE) {
				$this->getContextKey('response')->sendError('Unknown record id: ' . $recordid);
			}

			return $record;
		}

		private function checkUserHasRecordRegex() {
			$key = $this->hasContextKey('domainkey') ? $this->getContextKey('domainkey') : $this->getContextKey('key');
			if ($key instanceof APIKey || $key instanceof DomainKey) {
				return $key->hasRecordRegex();
			}

			return false;
		}

		private function checkUserCanEditRecord($rrtype, $name) {
			$key = $this->hasContextKey('domainkey') ? $this->getContextKey('domainkey') : $this->getContextKey('key');
			if ($key instanceof APIKey || $key instanceof DomainKey) {
				if (!$key->canEditRecord($rrtype, $name)) {
					$this->getContextKey('response')->sendError('This API Key has a regex restriction and is not permitted to make changes to: "' . $rrtype . ' ' . $name . '".');
				}
			}
		}

		/**
		 * Check if the current user has sufficient access to this domain.
		 * This will throw an API error if the user does not have access, else
		 * return true.
		 *
		 * @param $domain Domain object to check. (if FALSE, return true)
		 * @param $required Array of valid access levels.
		 * @param $silent (Default: false) If true, don't throw an error just return false.
		 * @return True
		 */
		protected function checkAccess($domain, $required, $silent = false) {
			if ($this->isAdminMethod()) {
				return true;
			}

			if ($domain !== FALSE && !in_array($domain->getAccess($this->getContextKey('user')), $required)) {
				if ($silent) { return false; }
				$this->getContextKey('response')->sendError('You do not have the required access to the domain: ' . $domain->getDomain());
			}

			return true;
		}

		/**
		 * Check if the given domain is an alias of another, and throw an error
		 * if it is.
		 *
		 * This is used to restrict access from certain endpoints on aliases.
		 *
		 * @param $domain to check
		 * @return true if we are allowed, or returns an error to the caller.
		 */
		protected function checkAliasOf($domain) {
			if ($domain->getAliasOf() != null) {
				$this->getContextKey('response')->sendError('This endpoint is unavailable for aliased domains.');
			}
		}

		/**
		 * Get information about a record.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @param $record Record object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function getRecordID($domain, $record) {
			$r = $record->toArray();
			unset($r['domain_id']);
			$r['name'] = do_idn_to_utf8($r['name']);

			$this->getContextKey('response')->data($r);

			return true;
		}

		/**
		 * Get all records for this domain.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @param $filter Optional array of filters.
		 * @return TRUE if we handled this method.
		 */
		protected function getRecords($domain, $filter = null) {
			if (!is_array($filter)) { $filter = []; }
			$nameFilter = array_key_exists('name', $filter) ? $filter['name'] : NULL;
			$typeFilter = array_key_exists('type', $filter) ? $filter['type'] : NULL;

			if (endsWith($nameFilter, $domain->getDomain() . '.')) {
				$nameFilter = preg_replace('#\.?' . preg_quote($domain->getDomain(), '#') . '\.$#', '', $nameFilter);
			}

			$records = $domain->getRecords($nameFilter, $typeFilter);
			$list = [];
			$hasNS = false;
			foreach ($records as $record) {
				$r = $record->toArray();
				unset($r['domain_id']);
				$r['name'] = preg_replace('#\.?' . preg_quote($domain->getDomain(), '#') . '$#', '', do_idn_to_utf8($r['name']));
				$list[] = $r;

				$hasNS = $hasNS || ($r['type'] == 'NS' && !parseBool($r['disabled']) && $r['name'] === '');
			}
			// TODO: hasNS needs to resolve clone records.
			// This could be done better.
			$hasNS = $domain->getRecordsInfo()['hasNS'];

			$this->getContextKey('response')->set('records', $list);
			$this->getContextKey('response')->set('hasNS', $hasNS);

			// Only include SOA in unfiltered.
			if (count($filter) == 0) {
				$this->getContextKey('response')->set('soa', $domain->getSOARecord()->parseSOA());
			}

			return true;
		}

		protected function getDomainInfoArray($domain) {
			$r = $domain->toArray();
			$r['domain'] = do_idn_to_utf8($r['domain']);

			$r['aliases'] = [];
			$r['aliases']['direct'] = [];
			$r['aliases']['indirect'] = [];

			$checkDomains = [];
			foreach ($domain->getAliases() as $alias) {
				$r['aliases']['direct'][] = $alias->getDomain();
				$checkDomains = array_merge($checkDomains, $alias->getAliases());
			}
			if (empty($r['aliases']['direct'])) { unset($r['aliases']['direct']); } else { sort($r['aliases']['direct']); }

			while ($alias = array_shift($checkDomains)) {
				$r['aliases']['indirect'][] = $alias->getDomain();
				$checkDomains = array_merge($checkDomains, $alias->getAliases());
			}
			if (empty($r['aliases']['indirect'])) { unset($r['aliases']['indirect']); } else { sort($r['aliases']['indirect']); }

			if ($domain->getAliasOf() != null) {
				$ad = $domain->getAliasDomain();
				$r['aliasof'] = $ad->getDomain();
				if ($ad->getAliasOf() != null) {
					$r['superalias'] = $ad->getAliasDomain(true)->getDomain();
				}
			} else {
				$soa = $domain->getSOARecord();
				$r['SOA'] = ($soa === FALSE) ? FALSE : $soa->parseSOA();
			}

			$keys = $domain->getDSKeys();
			if (!empty($keys)) {
				$r['DNSSEC'] = [];
				$r['DNSSEC']['parsed'] = [];

				// https://www.iana.org/assignments/ds-rr-types/ds-rr-types.xhtml
				$digestTypes = [];
				$digestTypes[1] = 'SHA-1';
				$digestTypes[2] = 'SHA-256';
				$digestTypes[3] = 'GOST R 34.11-94';
				$digestTypes[4] = 'SHA-384';

				// https://www.iana.org/assignments/dns-sec-alg-numbers/dns-sec-alg-numbers.xhtml
				$algorithmTypes = [];
				$algorithmTypes[1] = 'RSA/MD5 (Deprecated)';
				$algorithmTypes[2] = 'Diffie-Hellman';
				$algorithmTypes[3] = 'DSA/SHA1';
				$algorithmTypes[5] = 'RSA/SHA-1';
				$algorithmTypes[6] = 'DSA-NSEC3-SHA1';
				$algorithmTypes[7] = 'RSASHA1-NSEC3-SHA1';
				$algorithmTypes[8] = 'RSA/SHA-256';
				$algorithmTypes[10] = 'RSA/SHA-512';
				$algorithmTypes[12] = 'GOST R 34.10-2001';
				$algorithmTypes[13] = 'ECDSA Curve P-256 with SHA-256';
				$algorithmTypes[14] = 'ECDSA Curve P-384 with SHA-384';
				$algorithmTypes[15] = 'Ed25519';
				$algorithmTypes[16] = 'Ed448';

				$flagTypes = [];
				$flagTypes[256] = 'ZSK';
				$flagTypes[257] = 'KSK';

				// Index ZoneKey objects by key ID for signing state lookup
				$zoneKeysByID = [];
				foreach ($domain->getZoneKeys() as $zk) {
					$zoneKeysByID[$zk->getKeyID()] = $zk;
				}

				$dsCount = [];

				foreach ($keys as $keyrec) {
					$rr = $keyrec->getType();
					$data = $keyrec->getContent();

					if ($rr == 'DS') {
						$bits = explode(' ', $data);

						$keyID = $bits[0];
						$algorithm = $bits[1];
						$type = $bits[2];
						$digest = $bits[3];

						if ($type == '1') { continue; } // Skip SHA-1

						if (!isset($dsCount[$keyID])) { $dsCount[$keyID] = 0; }
						$dsCount[$keyID]++;

						$r['DNSSEC']['parsed'][$keyID]['Key ID'] = $keyID;
						$r['DNSSEC']['parsed'][$keyID]['Digest ' . $dsCount[$keyID]] = $digest;
						$r['DNSSEC']['parsed'][$keyID]['Digest ' . $dsCount[$keyID] . ' Type'] = (isset($digestTypes[$type]) ? $digestTypes[$type] : 'Other') . ' (' . $type . ')';
					} else if ($rr == 'DNSKEY') {
						$bits = explode(' ', $data, 4);

						$flags = $bits[0];
						$protocol = $bits[1];
						$algorithm = $bits[2];
						$key = preg_replace('#\s+#', "\n", $bits[3]);

						$keyID = Dig::computeKeytag($flags, $protocol, $algorithm, $key);

						$r['DNSSEC']['parsed'][$keyID]['Algorithm'] = (isset($algorithmTypes[$algorithm]) ? $algorithmTypes[$algorithm] : 'Other') . ' (' . $algorithm . ')';
						$r['DNSSEC']['parsed'][$keyID]['Public Key'] = $key;
						$r['DNSSEC']['parsed'][$keyID]['Flags'] = (isset($flagTypes[$flags]) ? $flagTypes[$flags] : 'Other') . ' (' . $flags . ')';
						$r['DNSSEC']['parsed'][$keyID]['Protocol'] = $protocol;

						// Add signing state from ZoneKey if checked
						if (isset($zoneKeysByID[$keyID]) && $zoneKeysByID[$keyID]->getSigningCheckTime() > 0) {
							$isSigning = $zoneKeysByID[$keyID]->getIsSigning();
							$atParent = $zoneKeysByID[$keyID]->getAtParent();
							$r['DNSSEC']['parsed'][$keyID]['Signing'] = ($isSigning === null) ? 'Unknown' : ($isSigning ? 'Yes' : 'No');
							$r['DNSSEC']['parsed'][$keyID]['At Parent'] = ($atParent === null) ? 'Unknown' : ($atParent ? 'Yes' : 'No');
							$r['DNSSEC']['parsed'][$keyID]['Signing Check Time'] = date('Y-m-d H:i:s', $zoneKeysByID[$keyID]->getSigningCheckTime());
						}
					}

					if (!isset($r['DNSSEC'][$rr])) { $r['DNSSEC'][$rr] = []; }
					$r['DNSSEC'][$rr][] = $keyrec->__toString();
				}

				if (empty($r['DNSSEC']['parsed'])) { unset($r['DNSSEC']['parsed']); }
			}

			if (!$this->isAdminMethod() && !($this->getContextKey('user') instanceof DomainKeyUser)) {
				$r['userdata'] = [];

				$ui = UserDomainCustomData::loadFromUserDomainKey($this->getContextKey('db'), $this->getContextKey('user')->getID(), $domain->getID());
				if ($ui !== false) {
					foreach ($ui as $d) {
						$r['userdata'][$d->getKey()] = $d->getValue();
					}
				}
			}

			$r['delegation'] = $this->getDelegationInfoArray($domain);
			$r['delegationstate'] = $domain->getDelegationState();

			$r['access'] = $domain->getAccess($this->getContextKey('user'));

			return $r;
		}

		/**
		 * Get information about this domain.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function getDomainInfo($domain) {
			$this->getContextKey('response')->data($this->getDomainInfoArray($domain));

			return true;
		}

		/**
		 * Get information about how this domain is delegated to by a parent
		 * domain that we also host.
		 *
		 * This also keeps the stored delegation state up to date.
		 *
		 * @param $domain Domain object to check.
		 * @param $info (Optional) Result of $domain->getDelegationInfo() if
		 *              already known.
		 * @return Array of delegation info, or null if there is no parent.
		 */
		protected function getDelegationInfoArray($domain, $info = FALSE) {
			if ($info === FALSE) { $info = $domain->getDelegationInfo(); }

			$state = ($info === null) ? 'none' : $info['state'];
			if ($domain->getDelegationState() != $state) {
				$domain->setDelegationState($state)->save();
			}

			if ($info === null) { return null; }

			$parent = $info['parentDomain'];

			$r = [];
			foreach (['parent', 'parentAlias', 'parentSigned', 'state', 'ns', 'ds', 'glue', 'managed'] as $k) {
				$r[$k] = $info[$k];
			}

			$r['expected'] = [];
			foreach ($info['expected'] as $type => $records) {
				$r['expected'][$type] = [];
				foreach ($records as $rec) {
					$r['expected'][$type][] = ['name' => rtrim($rec['Name'], '.'), 'type' => $rec['Type'], 'content' => rtrim($rec['Address'], '.')];
				}
			}

			// Only show what the parent has if the user can see it.
			$r['hasConflicts'] = !empty($info['conflicts']);
			if ($this->checkAccess($parent, ['read', 'write', 'admin', 'owner'], true)) {
				$r['conflicts'] = [];
				foreach ($info['conflicts'] as $record) {
					$c = $record->toArray();
					unset($c['domain_id']);
					unset($c['remote_domain_id']);
					$c['name'] = do_idn_to_utf8($c['name']);
					$r['conflicts'][] = $c;
				}
			}

			$r['canFix'] = !$info['parentAlias'] && $this->checkPermissions(['domains_write'], true) && $this->checkAccess($parent, ['write', 'admin', 'owner'], true);

			return $r;
		}

		/**
		 * Change the delegation to this domain from its parent.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function setDelegation($domain) {
			$data = $this->getContextKey('data');
			$data = (isset($data['data']) && is_array($data['data'])) ? $data['data'] : [];

			$ns = array_key_exists('ns', $data) ? parseBool($data['ns']) : true;
			$ds = array_key_exists('ds', $data) ? parseBool($data['ds']) : null;
			$deleteExisting = array_key_exists('deleteExisting', $data) ? parseBool($data['deleteExisting']) : false;

			$res = $this->doSetDelegation($domain, $ns, $ds, $deleteExisting);
			if (isset($res['error'])) {
				$this->getContextKey('response')->sendError($res['error'], $res['errors'] ?? []);
			}

			$this->getContextKey('response')->data($res);
			return true;
		}

		/**
		 * Change the delegation to a domain from its parent.
		 *
		 * The parent gets a single RRCLONE record for the domain which keeps
		 * its NS (and optionally DS) records in sync with the domain.
		 *
		 * @param $domain Domain to delegate to.
		 * @param $ns Should the parent have NS records for the domain? If not,
		 *            any existing delegation we manage will be removed.
		 * @param $ds Should the parent have DS records for the domain? null
		 *            means only if the parent is signed.
		 * @param $deleteExisting Delete any other records in the parent at or
		 *                        below the domain? If false and there are some,
		 *                        nothing will be changed.
		 * @return Array with 'delegation' (and 'serial' if anything changed),
		 *         or with 'error' (and maybe 'errors') if nothing was changed.
		 */
		protected function doSetDelegation($domain, $ns, $ds, $deleteExisting) {
			$parent = $domain->findParent();
			if ($parent === FALSE || $parent->isDisabled()) {
				return ['error' => 'There is no parent domain for ' . $domain->getDomain() . ' to delegate from.'];
			}

			if (!$this->checkAccess($parent, ['write', 'admin', 'owner'], true)) {
				return ['error' => 'You do not have the required access to the parent domain: ' . $parent->getDomain()];
			}

			if ($parent->getAliasOf() != null) {
				return ['error' => 'The parent domain ' . $parent->getDomain() . ' is an alias, so records can not be added to it.'];
			}

			if ($ds && !$ns) {
				return ['error' => 'DS records can only be added to the parent along with NS records.'];
			}

			$info = $domain->getDelegationInfo($parent);
			if ($ds === null) { $ds = $info['parentSigned']; }

			$wantedTypes = $ns ? ($ds ? ['NS', 'DS'] : ['NS']) : [];
			$currentTypes = ($info['managed'] === FALSE) ? [] : $info['managed'];
			sort($currentTypes);
			$sortedWantedTypes = $wantedTypes;
			sort($sortedWantedTypes);

			$records = [];
			if ($ns && !empty($info['conflicts'])) {
				if (!$deleteExisting) {
					$conflicts = [];
					foreach ($info['conflicts'] as $record) {
						$conflicts[] = $record->getName() . ' ' . $record->getType() . ' ' . $record->getContent();
					}

					return ['error' => 'The parent domain already has records at or below ' . $domain->getDomain() . ' which need to be deleted first.', 'errors' => $conflicts];
				}

				foreach ($info['conflicts'] as $record) {
					$records[] = ['id' => $record->getID(), 'delete' => true];
				}
			}

			if (empty($records) && count($info['managedRecords']) <= 1 && $currentTypes == $sortedWantedTypes) {
				// Already as wanted.
				return ['delegation' => $this->getDelegationInfoArray($domain, $info)];
			}

			foreach ($info['managedRecords'] as $record) {
				$records[] = ['id' => $record->getID(), 'delete' => true];
			}

			if ($ns) {
				$records[] = ['name' => $domain->getDomain() . '.',
				              'type' => 'RRCLONE',
				              'content' => '(' . implode(',', $wantedTypes) . ') ' . $domain->getDomain(),
				              'ttl' => 0,
				              'comment' => 'Delegation to ' . $domain->getDomain(),
				             ];
			}

			$res = $this->applyRecordChanges($parent, $records);
			if (isset($res['errors'])) {
				return ['error' => 'There was errors updating the parent domain.', 'errors' => $res['errors']];
			}

			return ['serial' => $res['serial'], 'delegation' => $this->getDelegationInfoArray($domain)];
		}

		private function generate_keytag($flags, $prot, $algo, $key) {
			return Dig::computeKeytag($flags, $prot, $algo, $key);
		}

		/**
		 * Force domain to re sync.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function getDomainSync($domain) {
			EventQueue::get()->publish('domain.sync', [$domain->getID()]);
			return true;
		}

		/**
		 * Get zone data in BIND format.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @param $type Type of zone file to export as.
		 * @param $raw Export Special records (eg RRCLONE) as-is?
		 * @return TRUE if we handled this method.
		 */
		protected function getDomainExport($domain, $type, $raw) {
			try {
				$zfh = ZoneFileHandler::get($type);
				$output = $zfh->generateZoneFile($domain->getDomain(), $domain->getRecordsInfo(true, $raw));

				$this->getContextKey('response')->data(['zone' => $output]);
			} catch (Exception $ex) {
				$this->getContextKey('response')->sendError('Unable to export zone. (' . $ex->getMessage() . ')');
			}

			return true;
		}



		/**
		 * Import zone data as BIND format.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @param $type Type of zone file to import from.
		 * @return TRUE if we handled this method.
		 */
		protected function doDomainImport($domain, $type) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']['zone'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			if ($this->checkUserHasRecordRegex()) {
				$this->getContextKey('response')->sendError('This session is not permitted to overwrite zone data.');
			}

			// Optionally replace the apex NS records in the zone with our own.
			// This can either be a list of nameservers, or `true` to use the
			// system default nameservers.
			$replaceNameservers = NULL;
			if (isset($data['data']['replaceNameservers'])) {
				$wanted = $data['data']['replaceNameservers'];

				if (is_array($wanted)) {
					$replaceNameservers = [];
					foreach ($wanted as $ns) {
						if (!is_string($ns) || trim($ns) === '') {
							$this->getContextKey('response')->sendError('Invalid nameserver provided in replaceNameservers.');
						}
						$replaceNameservers[] = trim($ns);
					}
				} else if (parseBool($wanted)) {
					$replaceNameservers = [];
					foreach (getSystemDefaultRecords() as $r) {
						if (strtoupper($r['type']) == 'NS' && ($r['name'] ?? '') === '') {
							$replaceNameservers[] = $r['content'];
						}
					}
				}

				if ($replaceNameservers !== NULL) {
					$replaceNameservers = array_values(array_unique($replaceNameservers));
					if (empty($replaceNameservers)) {
						$this->getContextKey('response')->sendError('No nameservers available to replace with.');
					}
				}
			}

			$zoneData = [];

			try {
				$zfh = ZoneFileHandler::get($type);

				$zoneData = $zfh->parseZoneFile($domain->getDomain(), $data['data']['zone']);
			} catch (Exception $ex) {
				$this->getContextKey('response')->sendError('Unable to import zone. (' . $ex->getMessage() . ')');
			}

			$soa = $domain->getSOARecord();
			$parsedsoa = $soa->parseSOA();

			if ($replaceNameservers !== NULL) {
				$parsedsoa['primaryNS'] = rtrim($replaceNameservers[0], '.') . '.';
			} else {
				$parsedsoa['primaryNS'] = $zoneData['soa']['Nameserver'];
			}
			$parsedsoa['adminAddress'] = $zoneData['soa']['Email'];
			$parsedsoa['serial'] = $domain->getNextSerial($parsedsoa['serial']);
			$parsedsoa['refresh'] = $zoneData['soa']['Refresh'];
			$parsedsoa['retry'] = $zoneData['soa']['Retry'];
			$parsedsoa['expire'] = $zoneData['soa']['Expire'];
			$parsedsoa['minttl'] = $zoneData['soa']['MinTTL'];

			$oldSoa = json_encode($soa);
			try {
				$soa->updateSOAContent($parsedsoa);
				$soa->validate();
			} catch (Exception $ex) {
				$this->getContextKey('response')->sendError('Import Error: ' . $ex->getMessage());
			}

			$newRecords = [];
			$skippedRecords = $zoneData['skipped'] ?? [];
			$nsTTL = '';

			foreach ($zoneData['records'] as $type => $entries) {
				foreach ($entries as $rname => $records) {
					foreach ($records as $record) {
						$r = (new Record($domain->getDB()))->setDomainID($domain->getID());
						$r->setFromBindInfo($domain->getDomain(), $rname, $type, $record);

						$name = $r->getName();
						$ttl = $r->getTTL();

						// Skip record types we don't support.
						if (!in_array($type, Record::getValidRecordTypes())) {
							$skippedRecords[] = $name . ' ' . $type . ' ' . $record['Address'] . ' (unsupported record type)';
							continue;
						}

						// Skip out-of-zone records (eg glue for external nameservers).
						$lowerName = strtolower($name);
						$lowerDomain = strtolower($domain->getDomain());
						if ($lowerName != $lowerDomain && !endsWith($lowerName, '.' . $lowerDomain)) {
							$skippedRecords[] = $name . ' ' . $type . ' ' . $record['Address'] . ' (out of zone)';
							continue;
						}

						// Drop the zone's own apex NS records if we are replacing them,
						// but keep their TTL for the replacements.
						if ($replaceNameservers !== NULL && $type == 'NS' && $lowerName == $lowerDomain) {
							if ($nsTTL === '') { $nsTTL = $ttl; }
							continue;
						}

						// Test for cloudflare imports.
						if ($type == 'NS' && $r->getContent() == 'REPLACE&ME$WITH^YOUR@NAMESERVER') {
							foreach ($this->getDefaultRecords($domain) as $r) {
								if ($r->getType() == 'NS') {
									$r->setName($name);
									$r->setType($type);
									$r->setTTL($ttl);
									$r->setChangedAt(time());
									$r->setChangedBy($this->getContextKey('user')->getID());

									try {
										$r->validateContent();
									} catch (Exception $ex) {
										$this->getContextKey('response')->sendError('Import Error: ' . $ex->getMessage() . ' => ' . print_r($record, true));
									}

									$newRecords[] = $r;
								}
							}
						} else {
							$r->setChangedAt(time());
							$r->setChangedBy($this->getContextKey('user')->getID());

							try {
								$r->validateContent();
							} catch (Exception $ex) {
								$record['Type'] = $type;
								$this->getContextKey('response')->sendError('Import Error: ' . $ex->getMessage() . ' => ' . print_r($record, true));
							}

							$newRecords[] = $r;
						}
					}
				}
			}

			if ($replaceNameservers !== NULL) {
				foreach ($replaceNameservers as $ns) {
					$r = (new Record($domain->getDB()))->setDomainID($domain->getID());
					$r = $this->doUpdateRecord($domain, $r, ['name' => '', 'type' => 'NS', 'content' => $ns, 'ttl' => $nsTTL]);

					try {
						$r->validateContent();
					} catch (Exception $ex) {
						$this->getContextKey('response')->sendError('Import Error: ' . $ex->getMessage() . ' => NS ' . $ns);
					}

					$newRecords[] = $r;
				}
			}

			// The new records replace all the existing ones, so they only need
			// to be checked against each other rather than against the database.
			try {
				Record::validateRecordSet($domain, $newRecords);
			} catch (Exception $ex) {
				$this->getContextKey('response')->sendError('Import Error: ' . $ex->getMessage());
			}

			// Replace the old records.
			$this->getContextKey('db')->beginTransaction();
			$deletedRecords = $domain->getRecords();
			try {
				if (!Record::getSearch($domain->getDB())->where('domain_id', $domain->getID())->where('type', 'SOA', '!=')->delete()) {
					throw new ValidationFailed('Error removing old records.');
				}

				Record::insertAll($domain->getDB(), $newRecords);
			} catch (Exception $ex) {
				$this->getContextKey('db')->rollback();
				$this->getContextKey('response')->sendError('Import Error: ' . $ex->getMessage());
			}

			if ($soa->save()) {
				$this->getContextKey('db')->commit();

				$events = [];
				foreach ($deletedRecords as $r) {
					$events[] = ['record.delete', [$domain->getID(), $r->getID(), json_encode($r)]];
				}

				foreach ($newRecords as $r) {
					$events[] = ['record.add', [$domain->getID(), $r->getID(), json_encode($r)]];
				}

				$events[] = ['record.update', [$domain->getID(), $soa->getID(), $oldSoa, json_encode($soa)]];

				$events[] = ['domain.records.changed', [$domain->getID()]];
				$events[] = ['domain.hooks.call', [$domain->getID(), ['domain' => $domain->getDomainRaw(), 'type' => 'records_changed', 'reason' => 'import', 'serial' => $parsedsoa['serial'], 'time' => time()]]];

				EventQueue::get()->publishAll($events);

				$this->getContextKey('response')->set('serial', $parsedsoa['serial']);
				if (!empty($skippedRecords)) {
					$this->getContextKey('response')->set('skipped', $skippedRecords);
				}

			} else {
				$this->getContextKey('db')->rollback();
				$this->getContextKey('response')->sendError('Import Error: Unable to update SOA.');
			}

			return true;
		}


		/**
		 * Get who has access to a domain.
		 *
		 * @param $domain Domain object.
		 * @return Array containing `access` and `userinfo`
		 */
		private function getAccessInfo($domain) {
			$r = ['access' => [], 'userinfo' => []];

			foreach ($domain->getAccessUsers() as $e => $ui) {
				$r['access'][$e] = $ui['access'];
				unset($ui['access']);

				// Only say that this is managed if that stops it being changed.
				$provider = SSO::getAccessManager($ui['managed_by']);
				unset($ui['managed_by']);
				if ($provider !== FALSE) { $ui['managed_by'] = $provider['name']; }

				$r['userinfo'][$e] = $ui;
			}

			return $r;
		}

		/**
		 * Get access information about this domain.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function getDomainAccess($domain) {
			$r = $domain->toArray();
			$r = array_merge($r, $this->getAccessInfo($domain));

			$r['domain'] = do_idn_to_utf8($r['domain']);

			$this->getContextKey('response')->data($r);
			return true;
		}

		/**
		 * Update access information about this domain.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function updateDomainAccess($domain) {
			$hasDomainAdminAccess = $this->checkAccess($domain, ['admin', 'owner'], true);

			if ($this->checkUserHasRecordRegex()) {
				$this->getContextKey('response')->sendError('This session is not permitted to change domain data.');
			}

			$data = $this->getContextKey('data');
			if (!isset($data['data']['access']) || !is_array($data['data']['access']) || empty($data['data']['access'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			$self = $this->getContextKey('user');

			// If we're not an admin/owner, then we can still make minor
			// access changes, but we need to check these specifcally here.
			if (!$hasDomainAdminAccess) {
				// Remove all attempted changes, and add back in the allowed
				// ones.
				$oldData = $data['data'];
				$data['data'] = ['access' => []];

				foreach ($oldData['access'] as $email => $access) {
					// Only permit removing self.
					if ($email == $self->getEmail() && $access == 'none') {
						$data['data']['access'][$email] = 'none';
					}
				}
			}

			// Check that we still have valid data.
			if (!isset($data['data']['access']) || !is_array($data['data']['access']) || empty($data['data']['access'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			$users = User::findByAddress($this->getContextKey('db'), array_keys($data['data']['access']));

			foreach ($data['data']['access'] as $email => $access) {
				if (!array_key_exists($email, $users)) {
					$this->getContextKey('response')->sendError('No such user: ' . $email);
				}

				// This applies to everyone, as it would only get changed back.
				$provider = SSO::getAccessManager($domain->getAccessManagedBy($users[$email]));
				if ($provider !== FALSE) {
					$this->getContextKey('response')->sendError('Access for ' . $email . ' is managed by ' . $provider['name'] . '.');
				}

				$this->validAccessChange($domain, $users[$email], $access, $self);

				$domain->setAccess($users[$email]->getID(), $access);
			}
			$domain->save();

			foreach ($data['data']['access'] as $email => $access) {
				EventQueue::get()->publish('domain.access.changed', [$domain->getID(), $email, $access]);
			}

			$r = $domain->toArray();
			$r = array_merge($r, $this->getAccessInfo($domain));
			$r['domain'] = do_idn_to_utf8($r['domain']);

			$this->getContextKey('response')->data($r);
			return true;
		}

		/**
		 * Check if this is a valid access-change.
		 *  - Don't allow changing own access except to none.
		 *  - Don't allow setting access higher or equal than own access level.
		 *  - Don't allow changing the access of someone higher or equal than self
		 *
		 * @param $domain Domain object we are changing.
		 * @param $targetUser Target User
		 * @param $access Wanted access
		 * @param $self Self object.
		 * @return True if valid, or send an api error.
		 */
		protected function validAccessChange($domain, $targetUser, $access, $self) {
			if ($this->isAdminMethod()) {
				return true;
			}

			$selfAccess = $domain->getAccess($self);
			$targetAccess = $domain->getAccess($targetUser);
			$levels = ['none', 'read', 'write', 'admin', 'owner'];

			if ($targetUser->getID() == $self->getID() && $access == 'none') {
				return true;
			}
			if ($targetUser->getID() == $self->getID()) {
				$this->getContextKey('response')->sendError('You can\'t change your own access level');
			}
			if (array_search($access, $levels) >= array_search($selfAccess, $levels)) {
				$this->getContextKey('response')->sendError('You can\'t set an access level greater or equal to your own.');
			}
			if (array_search($targetAccess, $levels) >= array_search($selfAccess, $levels)) {
				$this->getContextKey('response')->sendError('You can\'t change the access level of someone who has greater or equal access to your own.');
			}
		}

		/**
		 * Get our list of domains.
		 *
		 * @return TRUE if we handled this method.
		 */
		protected function getDomainList() {
			if ($this->isAdminMethod()) {
				if (!isset($_REQUEST['contains']) && !isset($_REQUEST['search'])) {
					return $this->getDomainListAdmin();
				}
			}

			if (isset($_REQUEST['contains'])) {
				// Convert the requested domain into an array (eg foo.bar.baz.example.com => [foo, bar, baz, example, com])
				$bits = explode('.', $_REQUEST['contains']);

				// Domains can have at most 255 characters,
				// subdomains require a . between them leaving a maximum sub-domain count of ~128 levels deep.
				// If someone tries to look for more than this then just ignore them.
				$limit = 128;
				do {
					// Get the domain to look for ([foo, bar, baz, example, com] => foo.bar.baz.example.com)
					$dom = implode('.', $bits);

					// If we have an exact match for this domain, then only return it in the output.
					// There may be a nicer way to do this than asking the DB every time.
					if ($this->isAdminMethod()) {
						$domain = Domain::loadFromDomain($this->getContextKey('db'), $dom);
					} else {
						$domain = $this->getContextKey('user')->getDomainByName($dom);
					}
					if ($domain !== FALSE) {
						$domains[] = $domain;
						break;
					}

					// Remove the first entry from the array so that the next time we check the parent domain.
					// eg [foo, bar, baz, example, com] => [bar, baz, example, com] and the next check is bar.baz.example.com
					array_shift($bits);
				} while (!empty($bits) && $limit-- > 0);

				$this->getContextKey('response')->setHeader('contains', $_REQUEST['contains']);
			} else {
				// Just get them all.
				if ($this->isAdminMethod()) {
					$domainSearch = Domain::getSearch($this->getContextKey('db'));
					$domainSearch->order('domain');
					$domains = $domainSearch->find();
				} else {
					$domains = $this->getContextKey('user')->getDomains();
				}
			}

			$list = [];

			if (isset($_REQUEST['search'])) {
				$allDomains = $domains;
				$domains = [];
				foreach ($allDomains as $d) { $domains[$d->getID()] = $d; }
				unset($allDomains);

				$search = new Search($this->getContextKey('db')->getPDO(), 'records', ['id', 'domain_id', 'name', 'type', 'content', 'ttl', 'priority', 'disabled']);
				$search->where('domain_id', array_keys($domains));

				if (isset($_REQUEST['content'])) {
					$search->where('content', $_REQUEST['content']);
				} else {
					$this->getContextKey('response')->sendError('No data provided for search content.');
				}

				if (isset($_REQUEST['type'])) {
					$search->where('type', $_REQUEST['type']);
				}

				$search->order('domain_id');
				foreach ($search->getRows() as $r) {
					$domain = $domains[$r['domain_id']];

					if (!isset($list[$domain->getDomain()])) {
						$list[$domain->getDomain()] = ['records' => []];
					}

					unset($r['domain_id']);
					foreach (['disabled'] as $k) { if (!isset($r[$k])) { continue; }; $r[$k] = parseBool($r[$k]); }
					foreach (['id', 'domain_id', 'remote_domain_id', 'ttl', 'priority', 'changed_at', 'changed_by'] as $k) { if (!isset($r[$k])) { continue; }; $r[$k] = intvalOrNull($r[$k]); }
					$list[$domain->getDomain()]['records'][] = $r;
				}
			} else {
				if ($this->isAdminMethod()) {
					// Shouldn't get here. Abort if we do somehow.
					$this->getContextKey('response')->sendError('Invalid Request.');
				}

				$includeExtra = isset($_REQUEST['extra']);
				$wantedType = isset($_REQUEST['type']) ? $_REQUEST['type'] : '';

				$valData = [];
				$useValData = false;
				$valDataName = $wantedType;
				if ($wantedType == 'userdata' && isset($_REQUEST['key'])) {
					$useValData = true;
					$udcd = UserDomainCustomData::loadFromUserDomainKey($this->getContextKey('db'), $this->getContextKey('user')->getID(), null, $_REQUEST['key']);
					if (is_array($udcd)) {
						foreach ($udcd as $d) {
							$valData[$d->getDomainID()] = $d->getValue();
						}
					}
				}

				foreach ($domains as $domain) {
					if ($includeExtra) {
						$value = [];
						$value['access'] = $domain->getAccess($this->getContextKey('user'));
						$value['verification'] = ['state' => $domain->getVerificationState(), 'time' => $domain->getVerificationStateTime()];
						$value['dnssec'] = ['state' => $domain->getDnssecState()];
						$value['delegation'] = ['state' => $domain->getDelegationState()];
						if ($useValData && !empty($valDataName)) {
							$value[$valDataName] = isset($valData[$domain->getID()]) ? $valData[$domain->getID()] : '';
						}
					} else {
						if ($useValData) {
							$value = isset($valData[$domain->getID()]) ? $valData[$domain->getID()] : '';
						} else {
							$value = $domain->getAccess($this->getContextKey('user'));
						}
					}

					$list[$domain->getDomain()] = $value;
				}
			}

			$this->getContextKey('response')->data($list);

			return true;
		}

		/**
		 * Get list of all domains for admins.
		 *
		 * @return TRUE if we handled this method.
		 */
		protected function getDomainListAdmin() {
			$s = new Search($this->getContextKey('db')->getPDO(), 'domains', ['domain', 'disabled', 'verificationstate', 'verificationstatetime', 'dnssecstate', 'delegationstate']);
			$s->join('domain_access', '`domains`.`id` = `domain_access`.`domain_id`', 'LEFT');
			$s->join('users', '`users`.`id` = `domain_access`.`user_id`', 'LEFT');
			$s->select('users', 'email', 'user');
			$s->select('users', 'avatar', 'avatar');
			$s->select('domain_access', 'level', 'level');
			$s->order('domain');
			$rows = $s->getRows();

			$domains = [];
			foreach ($rows as $row) {
				$row['domain'] = do_idn_to_utf8($row['domain']);
				if (!array_key_exists($row['domain'], $domains)) {
					$domains[$row['domain']] = ['disabled' => $row['disabled'], 'users' => [], 'userinfo' => []];
				}

				$domains[$row['domain']]['users'][$row['user']] = $row['level'];
				$domains[$row['domain']]['userinfo'][$row['user']] = ['avatar' => $row['avatar']];
				$domains[$row['domain']]['verification'] = ['state' => $row['verificationstate'], 'time' => $row['verificationstatetime']];
				$domains[$row['domain']]['dnssec'] = ['state' => $row['dnssecstate']];
				$domains[$row['domain']]['delegation'] = ['state' => $row['delegationstate']];
			}

			$this->getContextKey('response')->data($domains);

			return true;
		}

		/**
		 * Can we set the domain owner?
		 */
		protected function canSetOwner() {
			if ($this->isAdminMethod()) {
				return $this->checkPermissions(['manage_domains'], true);
			} else {
				return false;
			}
		}

		/**
		 * Create a new domain.
		 *
		 * @return TRUE if we handled this method.
		 */
		protected function createDomain() {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for create.');
			}

			if ($this->checkUserHasRecordRegex()) {
				$this->getContextKey('response')->sendError('This session is not permitted to create domains.');
			}

			$domain = new Domain($this->getContextKey('user')->getDB());
			if (isset($data['data']['owner']) && $this->canSetOwner()) {
				if (!empty($data['data']['owner'])) {
					$newOwner = User::loadFromEmail($this->getContextKey('db'), $data['data']['owner']);

					if ($newOwner === FALSE) {
						$this->getContextKey('response')->sendError('Invalid owner specified: ' . $data['data']['owner']);
					} else {
						$domain->setAccess($newOwner->getID(), 'Owner');
					}
				}
			} else {
				$domain->setAccess($this->getContextKey('user')->getID(), 'Owner');
			}

			if (isset($data['data']['domain'])) {
				if (!Domain::validDomainName($data['data']['domain']) || isPublicSuffix($data['data']['domain']) || !hasValidPublicSuffix($data['data']['domain'])) {
					$this->getContextKey('response')->sendError('Invalid domain: ' . $data['data']['domain']);
				}

				if (!$this->isAdminMethod()) {
					foreach (BlockRegex::find($this->getContextKey('db'), ['domain_name' => 'true']) as $br) {
						if ($br->matches($data['data']['domain'])) {
							$this->getContextKey('response')->sendError('This domain name has been blocked from being added.');
						}
					}
				}

				$domain->setDomain($data['data']['domain']);
			} else {
				$this->getContextKey('response')->sendError('No domain name provided for create.');
			}

			$parent = $domain->findParent();
			if ($parent !== FALSE) {
				$this->checkAccess($parent, ['owner']);
			}

			// Delegate to the new domain from its parent unless asked not to.
			$delegate = ($parent !== FALSE) && parseBool($data['data']['delegate'] ?? true);

			$result = $this->updateDomain($domain, true);

			if ($delegate) {
				// Not worth failing the create over, as the domain will show
				// that the delegation needs fixing.
				$res = $this->doSetDelegation($domain, true, null, false);
				if (isset($res['error'])) {
					$this->getContextKey('response')->set('delegationError', $res['error']);
				} else {
					$this->getContextKey('response')->set('delegation', $res['delegation']);
				}
			}

			return $result;
		}

		/**
		 * Update this domain.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function updateDomain($domain, $isCreate = false) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}
			if ($this->checkUserHasRecordRegex()) {
				$this->getContextKey('response')->sendError('This session is not permitted to update domains.');
			}

			$oldName = $domain->getDomain();
			$oldSuperAlias = $domain->getAliasDomain(true);
			$oldSoa = json_encode($domain->getSOARecord());
			$this->doUpdateDomain($domain, $data['data'], $this->checkPermissions(['rename_domains'], true));
			$newName = $domain->getDomain();
			$newSuperAlias = $domain->getAliasDomain(true);
			$isRename = ($oldName != $newName);
			$aliasChanged = ($oldSuperAlias != $newSuperAlias);

			$this->getContextKey('db')->beginTransaction();

			try {
				$domain->validate();

				if ($isCreate) {
					$soa = $domain->getSOARecord();
					$soa->updateSOAContent(array_merge($soa->parseSOA(), getSystemDefaultSOA()));
				} else {
					$domain->getSOARecord()->validate();
				}

				if ($domain->save()) {
					$domain->getSOARecord()->setDomainID($domain->getID());
					$domain->getSOARecord()->validate();
				} else {
					$error = $domain->getLastError()[2];
					if (preg_match('#.*Duplicate entry.*domains_domain_unique.*#', $error)) {
						throw new ValidationFailed('Domain already exists');
					} else {
						throw new ValidationFailed('Unknown Error');
					}
				}

				if (!$domain->getSOARecord()->save()) {
					$error = $domain->getSOARecord()->getLastError()[2];
					throw new ValidationFailed('Unknown Error with SOA');
				}
			} catch (ValidationFailed $ex) {
				$this->getContextKey('db')->rollback();
				$this->getContextKey('response')->sendError('Error updating domain.', $ex->getMessage());
			}

			$triggerSuperAlias = false;

			if ($aliasChanged && $newSuperAlias !== FALSE) {
				// We have been aliased against a domain.
				// We need to find out which SOA is larger and bump up.

				// Get SOAs
				$mySOA = $domain->getSOARecord()->parseSOA();
				$parentSOA = $newSuperAlias->getSOARecord()->parseSOA();

				// If our serial is higher, we need to bump the superalias one
				// above us to ensure that when we write out a zone file based
				// on it, our SOA is higher so that we get updated by slave servers
				//
				// If it's already above us then we don't need to worry as
				// things will behave anyway.
				if ($mySOA['serial'] >= $parentSOA['serial']) {
					$oldSuperAliasSoa = json_encode($newSuperAlias->getSOARecord());
					$newSerial = $newSuperAlias->updateSerial($mySOA['serial']);
					$mySOA['serial'] = $newSerial;

					$triggerSuperAlias = true;
				}
			} else if ($aliasChanged && $newSuperAlias === FALSE) {
				// If we are removing an alias, we need to bump our SOA above
				// our old parent to force an update of slaves.
				$mySOA = $domain->getSOARecord()->parseSOA();
				$parentSOA = $oldSuperAlias->getSOARecord()->parseSOA();

				$mySOA['serial'] = $domain->getNextSerial($parentSOA['serial']);

				$domain->getSOARecord()->updateSOAContent($mySOA);
				$domain->getSOARecord()->save();
			}

			// Add default records.
			if ($isCreate) {
				$this->addDefaultRecords($domain);
			}

			$this->getContextKey('db')->commit();

			if ($isCreate) {
				EventQueue::get()->publish('domain.new', [$domain->getID()]);
				EventQueue::get()->publish('domain.add', [$domain->getID()]);
			} else if ($isRename) {
				EventQueue::get()->publish('domain.rename', [$oldName, $domain->getID()]);
			}

			if ($isCreate) {
				EventQueue::get()->publish('record.add', [$domain->getID(), $domain->getSOARecord()->getID(), json_encode($domain->getSOARecord())]);
			} else {
				EventQueue::get()->publish('record.update', [$domain->getID(), $domain->getSOARecord()->getID(), $oldSoa, json_encode($domain->getSOARecord())]);
			}

			// If we are triggering the superalias, no need to trigger us, we will
			// get indirectly triggered.
			if (!$triggerSuperAlias) {
				EventQueue::get()->publish('domain.records.changed', [$domain->getID()]);
			}

			$r = $this->getDomainInfoArray($domain);

			$serial = isset($r['SOA']) ? $r['SOA']['serial'] : $newSuperAlias->getSOARecord()->parseSOA()['serial'];

			EventQueue::get()->publish('domain.hooks.call', [$domain->getID(), ['domain' => $domain->getDomainRaw(), 'type' => 'domain_changed', 'reason' => 'update', 'serial' => $serial, 'time' => time()]]);

			if ($triggerSuperAlias) {
				// If we are here, $serial will be the serial of the super alias which is what we want...
				EventQueue::get()->publish('record.update', [$newSuperAlias->getID(), $newSuperAlias->getSOARecord()->getID(), $oldSuperAliasSoa, json_encode($newSuperAlias->getSOARecord())]);
				EventQueue::get()->publish('domain.records.changed', [$newSuperAlias->getID()]);
				EventQueue::get()->publish('domain.hooks.call', [$newSuperAlias->getID(), ['domain' => $newSuperAlias->getDomainRaw(), 'type' => 'domain_changed', 'reason' => 'update', 'serial' => $serial, 'time' => time()]]);
			}

			$this->getContextKey('response')->data($r);
			return true;
		}

		/**
		 * Add default records to a domain
		 *
		 * @param $domain Domain object to add records to.
		 */
		protected function addDefaultRecords($domain) {
			$defaultRecords = $this->getDefaultRecords($domain);

			foreach ($defaultRecords as $record) {
				try {
					$record->validate();
					if ($record->save()) {
						EventQueue::get()->publish('record.add', [$domain->getID(), $record->getID(), json_encode($record)]);
					}
				} catch (ValidationFailed $ex) { }
			}
		}

		/**
		 * Get default records for this domain
		 *
		 * @param $domain Domain object to add records to.
		 */
		protected function getDefaultRecords($domain) {
			// TODO: Allow some kind of per-user default, and only fall back to
			//       these if not specified.
			$defaultRecords = getSystemDefaultRecords();

			$records = [];
			foreach ($defaultRecords as $data) {
				$record = (new Record($domain->getDB()))->setDomainID($domain->getID());
				$record = $this->doUpdateRecord($domain, $record, $data);
				$records[] = $record;
			}
			return $records;
		}

		/**
		 * Actually handle doing to update for the domain object.
		 *
		 * @param $domain Domain object to update
		 * @param $data Array of data to use to modify this object.
		 * @param $allowSetName (Default: false) Allow us to change the name of the domain?
		 * @return $domain object after modification
		 */
		protected function doUpdateDomain($domain, $data, $allowSetName = false) {
			$keys = array('disabled' => 'setDisabled',
			              'defaultttl' => 'setDefaultTTL',
			             );

			if ($allowSetName) {
				$keys['domain'] = 'setDomain';
			}

			foreach ($keys as $k => $f) {
				if (array_key_exists($k, $data)) {
					$domain->$f($data[$k]);
				}
			}

			// Handle userdata if appropriate.
			if (array_key_exists('userdata', $data) && !$this->isAdminMethod() && !($this->getContextKey('user') instanceof DomainKeyUser)) {
				$uid = $this->getContextKey('user')->getID();
				$did = $domain->getID();
				foreach ($data['userdata'] as $key => $value) {
					$udcd = UserDomainCustomData::loadFromUserDomainKey($this->getContextKey('db'), $uid, $did, $key);
					if ($udcd == false) {
						if (empty($value)) { continue; } // No point continuing

						$oldValue = null;
						$udcd = (new UserDomainCustomData($this->getContextKey('db')))->setUserID($uid)->setDomainID($did)->setKey($key);
					} else {
						$oldValue = $udcd->getValue();
					}
					if (empty($value)) {
						$udcd->delete();
						EventQueue::get()->publish('domain.userdata.deleted', [$did, $uid, $key]);
					} else if ($value !== $oldValue) {
						$udcd->setValue($value)->save();
						EventQueue::get()->publish('domain.userdata.updated', [$did, $uid, $key, $oldValue, $value]);
					}
				}
			}


			$currentAlias = ($domain->getAliasOf() != null) ? strtolower($domain->getAliasDomain()->getDomainRaw()) : '';
			$wantedAlias = array_key_exists('aliasof', $data) ? strtolower(do_idn_to_ascii($data['aliasof'])) : '';

			// Handle AliasOf specially.
			if (array_key_exists('aliasof', $data) && $this->checkAccess($domain, ['owner'], true) && $wantedAlias != $currentAlias) {
				// Trying to change aliasof.

				if (empty($data['aliasof'])) {
					// Unalias Domain.
					$domain->setAliasOf(null);
				} else {
					// Find target domain.
					$target = Domain::loadFromDomain($this->getContextKey('db'), $data['aliasof']);
					if ($target != FALSE) {
						if ($target->getID() == $domain->getID()) {
							$this->getContextKey('response')->sendError('Domain can\'t be alias of self.');
						}

						$chainLength = 0;
						$testTarget = $target;
						while ($testTarget->getAliasOf() != null) {
							$testTarget = Domain::load($testTarget->getDB(), $testTarget->getAliasOf());
							if ($testTarget != FALSE && $testTarget->getID() == $domain->getID()) {
								$this->getContextKey('response')->sendError('Domain can\'t have an alias chain back to self.');
							}
							if ($chainLength++ > 5) {
								$this->getContextKey('response')->sendError('Alias chain too long.');
							}
						}

						if ($this->checkAccess($target, ['owner'], true)) {
							$domain->setAliasOf($target->getID());
						}
					}
				}
			}


			if ($domain->getAliasOf() == null && isset($data['SOA'])) {
				$soa = $domain->getSOARecord();
				$soa->updateSOAContent(array_merge($soa->parseSOA(), $data['SOA']));
			}

			return $domain;
		}

		/**
		 * Update an individual record.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @param $record Record object based on the 'record' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function updateRecordID($domain, $record) {
			$errorData = [];
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			// Check if we can edit this record.
			$this->checkUserCanEditRecord($record->getType(), $record->getName());

			if (isset($data['delete']) && parseBool($data['delete'])) {
				return $this->deleteRecordID($domain, $record);
			}

			$this->getContextKey('db')->beginTransaction();
			$oldRecord = json_encode($record);
			$record = $this->doUpdateRecord($domain, $record, $data['data']);

			// Check again incase the name changed, key must be able to edit both.
			$this->checkUserCanEditRecord($record->getType(), $record->getName());
			$serial = -1;
			try {
				if ($record->hasChanged()) {
					$record->validate();
					if ($record->save()) {
						$validity = $domain->checkZoneValidity();

						if ($validity[0] != TRUE) {
							$errorData['checkzone'] = $validity[1];
							throw new ValidationFailed('Zone check failed.');
						}
						$this->getContextKey('db')->commit();

						EventQueue::get()->publish('record.update', [$domain->getID(), $record->getID(), $oldRecord, json_encode($record)]);

						$oldSoa = json_encode($domain->getSOARecord());
						$serial = $domain->updateSerial();
						EventQueue::get()->publish('record.update', [$domain->getID(), $domain->getSOARecord()->getID(), $oldSoa, json_encode($domain->getSOARecord())]);
						EventQueue::get()->publish('domain.records.changed', [$domain->getID()]);
					}
				}
			} catch (ValidationFailed $ex) {
				$this->getContextKey('db')->rollback();
				$this->getContextKey('response')->sendError('Error updating record.', $ex->getMessage(), $errorData);
			}

			$r = $record->toArray();
			unset($r['domain_id']);
			$r['name'] = do_idn_to_utf8($r['name']);

			if ($serial > 0) {
				EventQueue::get()->publish('domain.hooks.call', [$domain->getID(), ['domain' => $domain->getDomainRaw(), 'type' => 'records_changed', 'reason' => 'update_record', 'serial' => $serial, 'time' => time()]]);
			}

			$this->getContextKey('response')->data($r);

			return true;
		}

		/**
		 * Update multiple records on a domain.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function updateRecords($domain) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			$res = $this->applyRecordChanges($domain, isset($data['data']['records']) ? $data['data']['records'] : []);
			if (isset($res['errors'])) {
				$this->getContextKey('response')->sendError('There was errors with the records provided.', $res['errors']);
			}

			$this->getContextKey('response')->data($res);
			return true;
		}

		/**
		 * Make changes to multiple records on a domain.
		 *
		 * Either all the changes are made, or none of them are.
		 *
		 * @param $domain Domain object to change.
		 * @param $records Array of records to change, as passed to updateRecords.
		 * @return Array of 'serial', 'changed' and 'zonecheck' if the changes
		 *         were made, else an array with just 'errors'.
		 */
		protected function applyRecordChanges($domain, $records) {
			$zonecheck = [];
			$errors = array();
			$recordsToBeSaved = array();
			$recordsToBeDeleted = array();
			$oldRecordStates = array();

			if (is_array($records)) {
				for ($i = 0; $i < count($records); $i++) {
					$r = $records[$i];

					$record = isset($r['id']) ? $domain->getRecord($r['id']) : (new Record($domain->getDB()))->setDomainID($domain->getID());
					if ($record === FALSE) {
						$errors[$i] = 'No such record ID: ' . $r['id'];
						continue;
					}

					if (isset($r['delete']) && parseBool($r['delete'])) {
						if ($record->isKnown()) {
							$recordsToBeDeleted[] = $record;
						}
					} else {
						if ($record->isKnown()) {
							// Check if we can edit this record.
							$this->checkUserCanEditRecord($record->getType(), $record->getName());
						}
						$oldRecordStates[$i] = json_encode($record);
						$this->doUpdateRecord($domain, $record, $r);
						// Check again incase the name changed, key must be able to edit both.
						$this->checkUserCanEditRecord($record->getType(), $record->getName());

						if ($record->hasChanged()) {
							$recordsToBeSaved[$i] = $record;
						}
					}
				}
			}

			$this->getContextKey('db')->beginTransaction();

			$changeCount = 0;

			$result = array();
			$deletedRecords = [];
			foreach ($recordsToBeDeleted as $record) {
				$r = $record->toArray();
				unset($r['domain_id']);
				$r['name'] = preg_replace('#\.?' . preg_quote($domain->getDomain(), '#') . '$#', '', do_idn_to_utf8($r['name']));
				$r['deleted'] = $record->delete();

				$result[] = $r;
				if ($r['deleted']) {
					$deletedRecords[] = $record;
					$changeCount++;
				}
			}

			$updatedRecords = [];
			$addedRecords = [];
			foreach ($recordsToBeSaved as $i => $record) {
				$r = $record->toArray();
				unset($r['domain_id']);

				try {
					$record->validate();
				} catch (ValidationFailed $ex) {
					$errors[$i] = 'Unable to validate record: ' . $ex->getMessage();
					continue;
				}

				$new = $record->getID() === NULL;
				$r['updated'] = $record->save();
				$r['id'] = $record->getID();
				$r['name'] = preg_replace('#\.?' . preg_quote($domain->getDomain(), '#') . '$#', '', do_idn_to_utf8($r['name']));
				$result[] = $r;
				if ($r['updated']) {
					if ($new) {
						$addedRecords[] = $record;
					} else {
						$updatedRecords[] = $record;
					}
					$changeCount++;
				}
			}

			if (empty($errors)) {
				$validity = $domain->checkZoneValidity();

				if ($validity[0] != TRUE) {
					$errors['checkzone'] = $validity[1];
				} else {
					$zonecheck = $validity[1];
				}
			}

			if (count($errors) > 0) {
				$this->getContextKey('db')->rollback();
				return ['errors' => $errors];
			}

			$this->getContextKey('db')->commit();

			// Only call hooks if we are not rolling back.
			foreach ($deletedRecords as $record) {
				EventQueue::get()->publish('record.delete', [$domain->getID(), $record->getID(), json_encode($record)]);
			}
			foreach ($updatedRecords as $i => $record) {
				EventQueue::get()->publish('record.update', [$domain->getID(), $record->getID(), $oldRecordStates[$i] ?? '{}', json_encode($record)]);
			}
			foreach ($addedRecords as $record) {
				EventQueue::get()->publish('record.add', [$domain->getID(), $record->getID(), json_encode($record)]);
			}

			if ($changeCount > 0) {
				$oldSoa = json_encode($domain->getSOARecord());
				$serial = $domain->updateSerial();
				EventQueue::get()->publish('record.update', [$domain->getID(), $domain->getSOARecord()->getID(), $oldSoa, json_encode($domain->getSOARecord())]);
				EventQueue::get()->publish('domain.records.changed', [$domain->getID()]);
			} else {
				$serial = $domain->getSOARecord()->parseSOA()['serial'];
			}

			if ($changeCount > 0) {
				EventQueue::get()->publish('domain.hooks.call', [$domain->getID(), ['domain' => $domain->getDomainRaw(), 'type' => 'records_changed', 'reason' => 'update_records', 'serial' => $serial, 'time' => time()]]);
			}

			$res = ['serial' => $serial, 'changed' => $result];
			if (!empty($zonecheck)) { $res['zonecheck'] = $zonecheck; }

			return $res;
		}

		/**
		 * Actually update a record.
		 *
		 * @param $domain Domain the record belongs to
		 * @param $record Record object to update.
		 * @param $data Data to use to update the record.
		 * @return The record after being updated.
		 */
		protected function doUpdateRecord($domain, $record, $data) {
			$keys = array('name' => 'setName',
			              'type' => 'setType',
			              'content' => 'setContent',
			              'ttl' => 'setTTL',
			              'priority' => 'setPriority',
			              'comment' => 'setComment',
			              'disabled' => 'setDisabled',
			             );

			if (array_key_exists('name', $data)) {
				if ($data['name'] == '@' || $data['name'] == '.') { $data['name'] = ''; }
				$isEmpty = empty($data['name']) && $data['name'] !== '0' && $data['name'] !== 0;

				if (!$isEmpty && endsWith($data['name'], $domain->getDomain() . '.')) {
					$data['name'] = rtrim($data['name'], '.');
				} else {
					if (!$isEmpty && !endsWith($data['name'], '.')) { $data['name'] .= '.'; }
					$data['name'] .= $domain->getDomain();
				}
			}

			if (array_key_exists('ttl', $data)) {
				if ($data['ttl'] === '') {
					$data['ttl'] = $domain->getDefaultTTL();
				}
			}

			foreach ($keys as $k => $f) {
				if (array_key_exists($k, $data)) {
					$record->$f($data[$k]);
				}
			}

			if ($record->hasChanged()) {
				$record->setChangedAt(time());
				$record->setChangedBy($this->getContextKey('user')->getID());
			}

			return $record;
		}

		/**
		 * Delete an individual record.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @param $record Record object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function deleteRecordID($domain, $record) {
			$this->checkUserCanEditRecord($record->getType(), $record->getName());
			$deleted = $record->delete();
			$this->getContextKey('response')->set('deleted', $deleted);
			if ($deleted) {
				EventQueue::get()->publish('record.delete', [$domain->getID(), $record->getID(), json_encode($record)]);

				$oldSoa = json_encode($domain->getSOARecord());
				$serial = $domain->updateSerial();
				EventQueue::get()->publish('record.update', [$domain->getID(), $domain->getSOARecord()->getID(), $oldSoa, json_encode($domain->getSOARecord())]);
				EventQueue::get()->publish('domain.records.changed', [$domain->getID()]);

				EventQueue::get()->publish('domain.hooks.call', [$domain->getID(), ['domain' => $domain->getDomainRaw(), 'type' => 'records_changed', 'reason' => 'delete_record', 'serial' => $serial, 'time' => time()]]);
			} else {
				$serial = $domain->getSOARecord()->parseSOA()['serial'];
			}

			$this->getContextKey('response')->set('serial', $serial);
			return true;
		}

		/**
		 * Delete all records for a domain.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @param $filter Optional array of filters.
		 * @return TRUE if we handled this method.
		 */
		protected function deleteRecords($domain, $filter = null) {
			if (!is_array($filter)) { $filter = []; }
			$nameFilter = array_key_exists('name', $filter) ? $filter['name'] : NULL;
			$typeFilter = array_key_exists('type', $filter) ? $filter['type'] : NULL;

			if (endsWith($nameFilter, $domain->getDomain() . '.')) {
				$nameFilter = preg_replace('#\.?' . preg_quote($domain->getDomain(), '#') . '\.$#', '', $nameFilter);
			}

			$records = $domain->getRecords($nameFilter, $typeFilter);
			$count = 0;
			// Check we can delete *all* the records before we delete any of them.
			foreach ($records as $record) {
				$this->checkUserCanEditRecord($record->getType(), $record->getName());
			}

			foreach ($records as $record) {
				if ($record->delete()) {
					$count++;
					EventQueue::get()->publish('record.delete', [$domain->getID(), $record->getID(), json_encode($record)]);
				}
			}
			$this->getContextKey('response')->set('deleted', $count);
			if ($count > 0) {
				$oldSoa = json_encode($domain->getSOARecord());
				$serial = $domain->updateSerial();

				EventQueue::get()->publish('record.update', [$domain->getID(), $domain->getSOARecord()->getID(), $oldSoa, json_encode($domain->getSOARecord())]);
				EventQueue::get()->publish('domain.records.changed', [$domain->getID()]);

				EventQueue::get()->publish('domain.hooks.call', [$domain->getID(), ['domain' => $domain->getDomainRaw(), 'type' => 'records_changed', 'reason' => 'delete_records', 'serial' => $serial, 'time' => time()]]);
			} else {
				$serial = $domain->getSOARecord()->parseSOA()['serial'];
			}

			$this->getContextKey('response')->set('serial', $serial);

			return true;
		}

		/**
		 * Delete a domain.
		 *
		 * @param $domain Domain object based on the 'domain' parameter.
		 * @return TRUE if we handled this method.
		 */
		protected function deleteDomain($domain) {
			$aliases = $domain->getAliases();
			$oldSOA = $domain->getSOARecord()->parseSOA();

			if ($this->checkUserHasRecordRegex()) {
				$this->getContextKey('response')->sendError('This session is not permitted to delete domains.');
			}

			$deleted = $domain->delete();
			$this->getContextKey('response')->data(['deleted' => $deleted]);
			if ($deleted) {
				EventQueue::get()->publish('domain.delete', [$domain->getID(), $domain->getDomainRaw()]);
				// The domain will be gone, the hooks won't exist, so we can't call them... Annoying.
				// EventQueue::get()->publish('call_domain_hooks', [$domain->getID(), ['domain' => $domain->getDomainRaw(), 'type' => 'domain_deleted', 'time' => time()]]);

				// We need to serial bump and rebuild all the direct children...
				foreach ($aliases as $alias) {
					$oldAliasSoa = json_encode($alias->getSOARecord());
					$serial = $alias->updateSerial($oldSOA['serial']);

					EventQueue::get()->publish('record.update', [$alias->getID(), $alias->getSOARecord()->getID(), $oldAliasSoa, json_encode($alias->getSOARecord())]);
					EventQueue::get()->publish('domain.records.changed', [$alias->getID()]);
					EventQueue::get()->publish('domain.hooks.call', [$alias->getID(), ['domain' => $alias->getDomainRaw(), 'type' => 'records_changed', 'reason' => 'parent_deleted', 'serial' => $serial, 'time' => time()]]);
				}

			}
			return true;
		}

		protected function getDomainKeys($domain) {
			$keys = DomainKey::getSearch($this->getContextKey('db'))->where('domain_id', $domain->getID())->find('domainkey');

			$result = [];
			foreach ($keys as $k => $v) {
				$result[$k] = $v->toArray();
				unset($result[$k]['id']);
				unset($result[$k]['domain_id']);
				unset($result[$k]['domainkey']);
				$result[$k]['maskedkey'] = $v->getKey(true);
			}

			$this->getContextKey('response')->data($result);

			return TRUE;
		}

		protected function getDomainKey($domain, $key) {
			$k = $key->toArray();
			unset($k['id']);
			unset($k['domain_id']);
			unset($k['domainkey']);
			$k['maskedkey'] = $key->getKey(true);

			$this->getContextKey('response')->data($k);

			return TRUE;
		}

		protected function createDomainKey($domain) {
			$key = (new DomainKey($this->getContextKey('db')))->setKey(TRUE)->setDomainID($domain->getID())->setCreated(time());
			return $this->updateDomainKey($domain, $key, true);
		}

		protected function updateDomainKey($domain, $key, $isCreate = false) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			if ($this->checkUserHasRecordRegex()) {
				$this->getContextKey('response')->sendError('This session is not permitted to modify domain keys.');
			}

			if ($key !== FALSE) {
				$oldKeyState = null;
				if (!$isCreate) {
					$oldKeyState = $key->toArray();
					unset($oldKeyState['id']);
					unset($oldKeyState['domain_id']);
					unset($oldKeyState['domainkey']);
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
				unset($k['domain_id']);
				unset($k['domainkey']);
				$k['maskedkey'] = $key->getKey(true);
				$k['updated'] = $key->save();
				if (!$k['updated']) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating key.', $ex->getMessage());
					} else {
						$this->getContextKey('response')->sendError('Error updating key: ' . $key->getKey(), $ex->getMessage());
					}
				} else if ($isCreate) {
					EventQueue::get()->publish('domain.key.created', [$domain->getID(), $key->getKey(true)]);
					$this->getContextKey('response')->data([$key->getKey() => $k]);
				} else {
					EventQueue::get()->publish('domain.key.updated', [$domain->getID(), $key->getKey(true), json_encode($oldKeyState), json_encode($k)]);
					$this->getContextKey('response')->data($k);
				}

				return TRUE;

			}
		}

		private function doUpdateKey($key, $data) {
			$keys = array('description' => 'setDescription',
			              'domains_read' => 'setDomainRead',
			              'domains_write' => 'setDomainWrite',
			              'recordregex' => 'setRecordRegex',
			             );

			foreach ($keys as $k => $f) {
				if (array_key_exists($k, $data)) {
					$key->$f($data[$k]);
				}
			}

			return $key;
		}

		protected function deleteDomainKey($domain, $key) {
			$maskedKey = $key->getKey(true);
			$deleted = $key->delete();
			if ($deleted) {
				EventQueue::get()->publish('domain.key.deleted', [$domain->getID(), $maskedKey]);
			}
			$this->getContextKey('response')->data(['deleted' => $deleted]);
			return TRUE;
		}

		protected function getDomainHooks($domain) {
			$hooks = DomainHook::getSearch($this->getContextKey('db'))->where('domain_id', $domain->getID())->find('id');

			$result = [];
			foreach ($hooks as $k => $v) {
				$result[$k] = $v->toArray();
				unset($result[$k]['id']);
				unset($result[$k]['domain_id']);
			}

			$this->getContextKey('response')->data($result);

			return TRUE;
		}

		protected function getDomainHook($domain, $hook) {
			$k = $hook->toArray();
			unset($k['id']);
			unset($k['domain_id']);
			$this->getContextKey('response')->data($k);

			return TRUE;
		}

		protected function createDomainHook($domain) {
			$hook = (new DomainHook($this->getContextKey('db')))->setDomainID($domain->getID())->setCreated(time());
			return $this->updateDomainHook($domain, $hook, true);
		}

		protected function updateDomainHook($domain, $hook, $isCreate = false) {
			$data = $this->getContextKey('data');
			if (!isset($data['data']) || !is_array($data['data'])) {
				$this->getContextKey('response')->sendError('No data provided for update.');
			}

			if ($hook !== FALSE) {
				$oldHookState = null;
				if (!$isCreate) {
					$oldHookState = $hook->toArray();
					unset($oldHookState['id']);
					unset($oldHookState['domain_id']);
					unset($oldHookState['password']);
				}

				$this->doUpdateHook($hook, $data['data']);

				try {
					$hook->validate();
				} catch (ValidationFailed $ex) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating Hook.', $ex->getMessage());
					} else {
						$this->getContextKey('response')->sendError('Error updating Hook: ' . $hook->getID(), $ex->getMessage());
					}
				}

				$k = $hook->toArray();
				unset($k['id']);
				unset($k['domain_id']);
				$k['updated'] = $hook->save();
				if (!$k['updated']) {
					if ($isCreate) {
						$this->getContextKey('response')->sendError('Error creating hook.');
					} else {
						$this->getContextKey('response')->sendError('Error updating hook: ' . $hook->getID());
					}
				} else if ($isCreate) {
					EventQueue::get()->publish('domain.hook.created', [$domain->getID(), $hook->getID()]);
					$this->getContextKey('response')->data([$hook->getID() => $k]);
				} else {
					$newHookState = $hook->toArray();
					unset($newHookState['id']);
					unset($newHookState['domain_id']);
					unset($newHookState['password']);
					EventQueue::get()->publish('domain.hook.updated', [$domain->getID(), $hook->getID(), json_encode($oldHookState), json_encode($newHookState)]);
					$this->getContextKey('response')->data($k);
				}

				return TRUE;

			}
		}

		private function doUpdateHook($hook, $data) {
			$keys = array('url' => 'setUrl',
			              'password' => 'setPassword',
			              'disabled' => 'setDisabled',
			             );

			foreach ($keys as $k => $f) {
				if (array_key_exists($k, $data)) {
					$hook->$f($data[$k]);
				}
			}

			return $hook;
		}

		protected function deleteDomainHook($domain, $hook) {
			$hookID = $hook->getID();
			$deleted = $hook->delete();
			if ($deleted) {
				EventQueue::get()->publish('domain.hook.deleted', [$domain->getID(), $hookID, $hook->getURL()]);
			}
			$this->getContextKey('response')->data(['deleted' => $deleted]);
			return TRUE;
		}
	}

	$router->addRoute('(GET|POST)', '/domains', new class extends Domains {
		function get() {
			$this->checkPermissions(['domains_read']);
			return $this->getDomainList();
		}

		function post() {
			$this->checkPermissions(['domains_write', 'domains_create']);
			return $this->createDomain();
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/domains/([^/]+)', new class extends Domains {
		function get($domain) {
			$this->checkPermissions(['domains_read']);
			$domain = $this->getDomainFromParam($domain);

			return $this->getDomainInfo($domain);
		}

		function post($domain) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			$hasWriteAccess = $this->checkAccess($domain, ['write', 'admin', 'owner'], true);

			$context = $this->getContext();

			if (!$hasWriteAccess) {
				// Check for read access if we don't have write access.
				$this->checkAccess($domain, ['read']);

				// Allow the user to change only their own user data.
				if (isset($context['data']['data']['userdata'])) {
					$context['data'] = ['data' => ['userdata' => $context['data']['data']['userdata']]];
					$this->setContext($context);
				} else {
					// Otherwise error out.
					$this->checkAccess($domain, ['write', 'admin', 'owner']);
				}
			}
			return $this->updateDomain($domain);
		}

		function delete($domain) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			$this->checkAccess($domain, ['owner']);
			return $this->deleteDomain($domain);
		}
	});

	$router->addRoute('(GET|POST)', '/domains/([^/]+)/access', new class extends Domains {
		function get($domain) {
			$this->checkPermissions(['domains_read']);

			$domain = $this->getDomainFromParam($domain);

			return $this->getDomainAccess($domain);
		}

		function post($domain) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			// This allows 'read' users because they need to be able to
			// remove themselves.
			//
			// updateDomainAccess does more checks itself.
			$this->checkAccess($domain, ['read', 'write', 'admin', 'owner']);
			return $this->updateDomainAccess($domain);
		}
	});

	$router->addRoute('(GET|POST)', '/domains/([^/]+)/delegation', new class extends Domains {
		function get($domain) {
			$this->checkPermissions(['domains_read']);
			$domain = $this->getDomainFromParam($domain);

			$this->getContextKey('response')->data(['delegation' => $this->getDelegationInfoArray($domain)]);
			return true;
		}

		function post($domain) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			return $this->setDelegation($domain);
		}
	});

	$router->get('/domains/([^/]+)/sync', new class extends Domains {
		function run($domain) {
			$this->checkPermissions(['domains_read']);

			$domain = $this->getDomainFromParam($domain);
			return $this->getDomainSync($domain);
		}
	});

	$router->get('/domains/([^/]+)/verify', new class extends Domains {
		function run($domain) {
			$this->checkPermissions(['domains_verify']);

			$domain = $this->getDomainFromParam($domain);
			EventQueue::get()->publish('domain.verify', [$domain->getID()]);
			return true;
		}
	});

	$router->get('/domains/([^/]+)/export(?:/([^/]+))?', new class extends Domains {
		function run($domain, $type = 'bind') {
			$this->checkPermissions(['domains_read']);

			$raw = false;
			if ($type == 'raw') {
				$raw = true;
				$type = 'bind';
			}

			$domain = $this->getDomainFromParam($domain);
			// $this->checkAliasOf($domain);
			return $this->getDomainExport($domain, $type, $raw);
		}
	});

	$router->post('/domains/([^/]+)/import(?:/([^/]+))?', new class extends Domains {
		function run($domain, $type = 'bind') {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);

			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			return $this->doDomainImport($domain, $type);
		}
	});

	$router->get('/domains/([^/]+)/stats', new class extends Domains {
		function run($domain) {
			$this->checkPermissions(['domains_stats']);

			$domain = $this->getDomainFromParam($domain);

			$time = isset($_REQUEST['time']) && ctype_digit($_REQUEST['time']) ? $_REQUEST['time'] : 3600;
			$type = isset($_REQUEST['type'])? $_REQUEST['type'] : "raw";

			$result = getDomainStats($domain, $type, $time);
			if ($result !== false) {
				$this->getContextKey('response')->data($result);
				return true;
			}
			return false;
		}
	});

	$router->get('/domains/([^/]+)/logs', new class extends Domains {
		function run($domain) {
			$this->checkPermissions(['domains_logs']);

			$domain = $this->getDomainFromParam($domain);

			$result = getDomainLogs($domain);
			if ($result !== false) {
				$this->getContextKey('response')->data($result);
				return true;
			}
			return false;
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/domains/([^/]+)/records', new class extends Domains {
		function get($domain) {
			$this->checkPermissions(['domains_read']);

			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);

			return $this->getRecords($domain);
		}

		function post($domain) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			return $this->updateRecords($domain);
		}

		function delete($domain) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			return $this->deleteRecords($domain);
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/domains/([^/]+)/records/([0-9]+)', new class extends Domains {
		function get($domain, $recordid) {
			$this->checkPermissions(['domains_read']);
			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$record = $this->getRecordFromParam($domain, $recordid);

			return $this->getRecordID($domain, $record);
		}

		function post($domain, $recordid) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$record = $this->getRecordFromParam($domain, $recordid);

			return $this->updateRecordID($domain, $record);
		}

		function delete($domain, $recordid) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$record = $domain !== FALSE ? $domain->getRecord($recordid) : FALSE;
			if ($record === FALSE) {
				$this->getContextKey('response')->sendError('Unknown record id for domain ' . $domain . ' : ' . $recordid);
			}

			return $this->deleteRecordID($domain, $record);
		}
	});

	$router->addRoute('(GET|DELETE)', '/domains/([^/]+)/record/([^/]*)', new class extends Domains {
		function get($domain, $rrname) {
			$this->checkPermissions(['domains_read']);

			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$filter = [];
			$filter['name'] = $rrname;
			return $this->getRecords($domain, $filter);
		}

		function delete($domain, $rrname) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$filter = [];
			$filter['name'] = $rrname;

			return $this->deleteRecords($domain, $filter);
		}
	});

	$router->addRoute('(GET|DELETE)', '/domains/([^/]+)/record/([^/]*)/([^/]+)', new class extends Domains {
		function get($domain, $rrname, $rrtype) {
			$this->checkPermissions(['domains_read']);

			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$filter = [];
			$filter['name'] = $rrname;
			$filter['type'] = $rrtype;

			return $this->getRecords($domain, $filter);
		}

		function delete($domain, $rrname, $rrtype) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);

			$this->checkAliasOf($domain);

			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$filter = [];
			$filter['name'] = $rrname;
			$filter['type'] = $rrtype;

			return $this->deleteRecords($domain, $filter);
		}
	});

	$router->addRoute('(GET|POST)', '/domains/([^/]+)/keys', new class extends Domains {
		function check() {
			parent::check();

			if ($this->getContextKey('user') instanceof DomainKeyUser) {
				throw new RouterMethod_AccessDenied('You must authenticate as a user to view domain keys.');
			}
		}

		function get($domain) {
			$this->checkPermissions(['domains_read']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);

			return $this->getDomainKeys($domain);
		}

		function post($domain) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);

			return $this->createDomainKey($domain);
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/domains/([^/]+)/keys/([^/]+)', new class extends Domains {
		function check() {
			parent::check();

			if ($this->getContextKey('user') instanceof DomainKeyUser) {
				throw new RouterMethod_AccessDenied('You must authenticate as a user to view domain keys.');
			}
		}

		function get($domain, $keyid) {
			$this->checkPermissions(['domains_read']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$key = $this->getKeyFromParam($domain, $keyid);

			return $this->getDomainKey($domain, $key);
		}

		function post($domain, $keyid) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$key = $this->getKeyFromParam($domain, $keyid);

			return $this->updateDomainKey($domain, $key);
		}

		function delete($domain, $keyid) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$key = $this->getKeyFromParam($domain, $keyid);

			return $this->deleteDomainKey($domain, $key);
		}
	});

	$router->addRoute('(GET|POST)', '/domains/([^/]+)/hooks', new class extends Domains {
		function get($domain) {
			$this->checkPermissions(['domains_read']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);

			return $this->getDomainHooks($domain);
		}

		function post($domain) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);

			return $this->createDomainHook($domain);
		}
	});

	$router->addRoute('(GET|POST|DELETE)', '/domains/([^/]+)/hooks/([0-9]+)', new class extends Domains {
		function get($domain, $hookid) {
			$this->checkPermissions(['domains_read']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$key = $this->getHookFromParam($domain, $hookid);

			return $this->getDomainHook($domain, $key);
		}

		function post($domain, $hookid) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$key = $this->getHookFromParam($domain, $hookid);

			return $this->updateDomainHook($domain, $key);
		}

		function delete($domain, $hookid) {
			$this->checkPermissions(['domains_write']);
			$domain = $this->getDomainFromParam($domain);
			$this->checkAliasOf($domain);
			$this->checkAccess($domain, ['write', 'admin', 'owner']);
			$key = $this->getHookFromParam($domain, $hookid);

			return $this->deleteDomainHook($domain, $key);
		}
	});

	$router->addRoute('GET|POST|DELETE', '/admin/(domains.*)', new class extends RouterMethod {
		function call($params) {
			$context = $this->getContext();
			$context['Admin Method'] = true;
			return $context['MethodRouter']->run($this->getRequestMethod(), $params[0], $context);
		}
	});
