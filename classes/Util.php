<?php

use cvweiss\redistools\RedisCache;
use cvweiss\redistools\RedisQueue;
use cvweiss\redistools\RedisTtlCounter;

function dire($msg)
{
	throw new Exception($msg);
}

class Util
{
	private static $queueStatsUpdated = null;

	public static function pluralize($string)
	{
		if (!self::endsWith($string, 's')) {
			return $string . 's';
		} else {
			return $string;
		}
	}

	/**
	 * @param string $haystack
	 * @param string $needle
	 */
	public static function startsWith($haystack, $needle)
	{
		$length = strlen($needle);

		return substr($haystack, 0, $length) === $needle;
	}

	public static function endsWith($haystack, $needle)
	{
		return substr($haystack, -strlen($needle)) === $needle;
	}

	public static function parseKillmailDelay($delay)
	{
		$delay = (int) $delay;
		return $delay >= 0 && $delay <= 5 ? $delay : 0;
	}

	private static $formatIskIndexes = array('', 'k', 'm', 'b', 't', 'k t', 'm t', 'b t');

	public static function formatIsk($value, $int = false)
	{
		$numDecimals = ($int || (((int) $value) == $value) && $value < 10000) ? 0 : 2;
		if ($value == 0) {
			return number_format(0, $numDecimals);
		}
		if ($value < 10000) {
			return number_format($value, $numDecimals);
		}
		$iskIndex = 0;
		while ($value > 999.99) {
			$value /= 1000;
			++$iskIndex;
		}

		return number_format($value, $numDecimals) . self::$formatIskIndexes[$iskIndex];
	}

	public static function convertUriToParameters($uri)
	{
		$uri = trim($uri);
		$s = substr($uri, 0, 1);
		$e = substr($uri, -1);
		//if ($s != '/' || $e != '/') Util::zout("Invalid? '$uri'");

		global $isApiRequest;
		$parameters = array();
		$entityRequiredSatisfied = false;
		$entityType = null;

		$split = explode('/', $uri);
		$splitSize = sizeof($split);

		// Remove the first and last keys since they are always empty
		array_shift($split);
		if (sizeof($split) > 1) unset($split[count($split) - 1]);

		$multi = false;
		$paginated = false;
		$startEndTiminated = false;
		$legalLargePagination = false;

		while (sizeof($split)) {
			$key = array_shift($split);
			switch ($key) {
				case '':
					dire("Please remove the double slash // from the call");
					break;
				case 'top':
				case 'topalltime':
				case 'stats':
				case 'daily':
				case 'ranks':
				case 'trophies':
				case 'scanalyzer':
				case 'wars':
				case 'supers':
				case 'corpstats':
				case 'sov':
					// These parameters can be safely ignored
					break;
				case 'reset':
				case 'api':
				case 'kills':
				case 'losses':
				case 'w-space':
				case 'lowsec':
				case 'nullsec':
				case 'highsec':
				case 'solo':
				case 'pretty':
					//case 'zkbOnly': # has been deprecated 
				case 'abyssal':
				case 'ganked':
					$parameters[$key] = true;
					break;
				case 'character':
				case 'characterID':
				case 'corporation':
				case 'corporationID':
				case 'alliance':
				case 'allianceID':
				case 'faction':
				case 'factionID':
				case 'ship':
				case 'shipID':
				case 'shipTypeID':
				case 'group':
				case 'groupID':
				case 'system':
				case 'solarSystemID':
				case 'systemID':
				case 'constellation':
				case 'constellationID':
				case 'region':
				case 'regionID':
				case 'location':
				case 'locationID':
				case 'warID':
					$value = array_shift($split);
					if (substr($value, 0, 1) === "0") dire("Do not prefix values with 0");
					if ($value != null) {
						if (strpos($key, 'ID') === false) {
							global $isApiRequest;
							if ($isApiRequest) dire("$key is invalid for API calls, please use {$key}ID");
							$key = $key . 'ID';
						}
						$legalLargePagination = ($key == 'characterID' || $key == 'corporationID' || $key == 'allianceID');
						if ($key == 'systemID') {
							$key = 'solarSystemID';
						} elseif ($key == 'shipID') {
							$key = 'shipTypeID';
						}
						$exploded = explode(',', $value);
						if (sizeof($exploded) > 1) {
							dire("Due to exccessive abuse, multiple values separated by commas are no longer supported");
						}
						$multi = sizeof($exploded) > 1;
						$ints = [];
						foreach ($exploded as $ex) {
							if (!ctype_digit((string) $ex)) dire("$ex is not an integer");
							$ints[] = (int) $ex;
						}
						if (sizeof($ints) > 1) {
							asort($ints);
							if (implode(",", $ints) != $value) {
								dire("multiple IDs must be in sequential order (sorry, but some people were abusing the ordering to avoid the cache)");
							}
						}

						if (sizeof($ints) == 0) {
							dire("Client requesting too few parameters.");
						}
						$parameters[$key] = $ints;
						$entityRequiredSatisfied = true;
						$entityType = $value;
					}
					break;
				case 'npc':
				case 'awox':
					$value = array_shift($split);
					if ($value != '0' && $value != '1') {
						dire("Only values of 0 or 1 allowed with the $key filter");
					}
					$parameters[$key] = $value;
					break;
				case 'finalblow-only':
					self::checkEntityRequirement($entityRequiredSatisfied, "Please provide an entity filter first.");
					$parameters[$key] = true;
					break;
				case 'page':
					self::checkEntityRequirement($entityRequiredSatisfied, "Please provide an entity filter first.");
					$value = array_shift($split);
					if (substr($value, 0, 1) === "0") dire("Do not prefix values with 0");
					if (!ctype_digit((string) $value)) dire("$value is not a valid entry for $key");
					$value = (int) $value;
					if ($value < 1) dire("page value <= 1 not allowed");
					if ($value > 100) dire("page value > 100 not allowed");
					$parameters[$key] = (int) $value;
					$paginated = true;
					break;
				case 'orderDirection':
					dire("orderDirection is no longer supported - sort it yourself :)");
				case 'pastSeconds':
					self::checkEntityRequirement($entityRequiredSatisfied, "Please provide an entity filter first.");
					$value = array_shift($split);
					if (substr($value, 0, 1) === "0") dire("Do not prefix values with 0");
					if (!ctype_digit((string) $value)) dire("$value is not a valid entry for $key");
					$value = (int) $value;
					if (($value / 86400) > 7) {
						dire('pastSeconds is limited to a max of 7 days');
					}
					$parameters[$key] = (int) $value;
					break;
				case 'startTime':
				case 'endTime':
					if ($isApiRequest) dire("startTime/endTime no longer supported in api because of abuse");
					self::checkEntityRequirement($entityRequiredSatisfied, "Please provide an entity filter first.");
					$value = array_shift($split);
					if (substr($value, 0, 1) === "0") dire("Do not prefix values with 0");
					$time = strtotime($value);
					if (strpos($uri, "region") !== false) {
						dire("Cannot use startTime/endTime with this entity. Use /api/history/{date}/ or the R2Z2 archives. See https://zkillboard.com/api/docs/#archives");
					}
					if ($time < 0) {
						dire("$value is not a valid time format");
					}
					if (($time % 3600) != 0) {
						dire("startTime and endTime must end with 00");
					}
					$parameters[$key] = $value;
					$startEndTiminated = true;
					break;
				case 'limit':
					dire("Due to abuse of the limit parameter to avoid caches the ability to modify limit has been revoked for all users");
				case 'no-attackers':
				case 'no-items':
				case 'asc':
				case 'desc':
				case 'json':
					dire("$key has been permanently disabled.");
					break;
				case 'beforeKillID':
				case 'afterKillID':
					dire("$key has been permanently disabled. Use page for pagination, R2Z2 for live killmails, or /api/history/{date}/ for historical data.");
					break;
				case 'killID':
					$value = array_shift($split);
					if (substr($value, 0, 1) === "0") dire("Do not prefix values with 0");
					if (!ctype_digit((string) $value)) {
						dire("$value is not a valid entry for $key");
					}
					if (isset($parameters[$key])) dire("duplicate key");
					$parameters[$key] = (int) $value;
					break;
				case 'iskValue':
					$value = array_shift($split);
					if (substr($value, 0, 1) === "0") dire("Do not prefix values with 0");
					if (!ctype_digit((string) $value)) dire("$value is not a valid entry for $key");
					$value = (int) $value;
					if ($value == 0 || $value % 500000000 != 0) {
						dire("$value is not a valid multiple of 5b ISK");
					}
					$parameters[$key] = (int) $value;
					break;
				case 'nolimit':
					// This can and should be ignored since its a parameter that will remove limits for battle eeports
					break;
				case 'year':
					self::checkEntityRequirement($entityRequiredSatisfied, "Please provide an entity filter first.");
					$value = array_shift($split);
					if (substr($value, 0, 1) === "0") dire("Do not prefix values with 0");
					if (!ctype_digit((string) $value)) dire("$value is not a valid entry for $key");
					$value = (int) $value;
					if ($value < 2007) dire("$value is not a valid entry for $key");
					if ($value > date('Y')) dire("$value is not a valid entry for $key");
					$parameters[$key] = $value;
					break;
				case 'month':
					self::checkEntityRequirement($entityRequiredSatisfied, "Please provide an entity filter first.");
					$value = array_shift($split);
					if (!ctype_digit((string) $value)) dire("$value is not a valid entry for $key");
					$value = (int) $value;
					if ($value < 1 || $value > 12) dire("$value is not a valid entry for $key");
					$parameters[$key] = $value;
					break;
				case 'xml':
					dire("xml formatting has been deprecated and is no longer supported");
				case 'label':
					$parameters['labels'] = array_shift($split);
					if ($parameters['labels'] == 'all') unset($parameters['labels']);
					break;
				case 'streambox':
					if (sizeof($split) != 0) dire('streambox must be the last parameter');
					$parameters['streambox'] = true;
					break;
                case 'account':
                    exit();
				default:
					if (substr($uri, 0, 5) == "/api/") {
						dire("$key is an invalid parameter");
					}
					throw new Exception("$key is an invalid parameter");
			}
		}

		if ($multi && $paginated) dire("Combining multiple IDs with pagination is no longer supported");
		if ($paginated && !$legalLargePagination && $parameters['page'] > 100) {
			//throw new Exception("Pages over characters, corporations, and alliances");
		}

		return $parameters;
	}

	private static function checkEntityRequirement($entityRequiredSatisfied, $message)
	{
		if ($entityRequiredSatisfied == false) {
			throw new Exception($message);
		}
	}

	public static function isActive($pageType, $currentPage, $retValue = 'active')
	{
		return strtolower($pageType) == strtolower($currentPage) ? $retValue : '';
	}

	private static $months = array('', 'JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC');

	public static function getMonth($month)
	{
		return self::$months[$month];
	}

	private static $longMonths = array(
		'',
		'January',
		'February',
		'March',
		'April',
		'May',
		'June',
		'July',
		'August',
		'September',
		'October',
		'November',
		'December',
	);

	public static function getLongMonth($month)
	{
		return self::$longMonths[(int) $month];
	}

	public static function isValidCallback($subject)
	{
		$identifier_syntax = '/^[$_\p{L}][$_\p{L}\p{Mn}\p{Mc}\p{Nd}\p{Pc}\x{200C}\x{200D}]*+$/u';

		$reserved_words = array(
			'break',
			'do',
			'instanceof',
			'typeof',
			'case',
			'else',
			'new',
			'var',
			'catch',
			'finally',
			'return',
			'void',
			'continue',
			'for',
			'switch',
			'while',
			'debugger',
			'function',
			'this',
			'with',
			'default',
			'if',
			'throw',
			'delete',
			'in',
			'try',
			'class',
			'enum',
			'extends',
			'super',
			'const',
			'export',
			'import',
			'implements',
			'let',
			'private',
			'public',
			'yield',
			'interface',
			'package',
			'protected',
			'static',
			'null',
			'true',
			'false',
		);

		return preg_match($identifier_syntax, $subject) && !in_array(mb_strtolower($subject, 'UTF-8'), $reserved_words);
	}

	/**
	 * @param string $haystack
	 */
	public static function strposa($haystack, $needles = array(), $offset = 0)
	{
		$chr = array();
		foreach ($needles as $needle) {
			$res = strpos($haystack, $needle, $offset);
			if ($res !== false) {
				$chr[$needle] = $res;
			}
		}
		if (empty($chr)) {
			return false;
		}

		return min($chr);
	}

	/**
	 * @param string $url
	 *
	 * @return string|null $result
	 */
	public static function getData($url, $cacheTime = 3600)
	{
		global $ipsAvailable, $baseAddr;

		$md5 = md5($url);
		$result = $cacheTime > 0 ? RedisCache::get($md5) : null;

		if (!$result) {
			$curl = curl_init();
			curl_setopt_array(
				$curl,
				array(
					CURLOPT_USERAGENT => "zKillboard dataGetter for site: {$baseAddr}",
					CURLOPT_TIMEOUT => 30,
					CURLOPT_POST => false,
					CURLOPT_FORBID_REUSE => false,
					CURLOPT_ENCODING => '',
					CURLOPT_URL => $url,
					CURLOPT_HTTPHEADER => array('Connection: keep-alive', 'Keep-Alive: timeout=10, max=1000'),
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_FAILONERROR => true,
				)
			);

			if (count($ipsAvailable) > 0) {
				$ip = $ipsAvailable[time() % count($ipsAvailable)];
				curl_setopt($curl, CURLOPT_INTERFACE, $ip);
			}
			$result = curl_exec($curl);
			if ($cacheTime > 0) {
				RedisCache::set($md5, $result, $cacheTime);
			}
		}

		return $result;
	}

	/**
	 * @param string $url
	 * @param array
	 * @param array
	 *
	 * @return array $result
	 */
	public static function postData($url, $postData = array(), $headers = array())
	{
		global $ipsAvailable, $baseAddr;
		$userAgent = "zKillboard dataGetter for site: {$baseAddr}";
		if (!isset($headers)) {
			$headers = array('Connection: keep-alive', 'Keep-Alive: timeout=10, max=1000');
		}

		$curl = curl_init();
		$postLine = '';

		if (!empty($postData)) {
			foreach ($postData as $key => $value) {
				$postLine .= $key . '=' . $value . '&';
			}
		}

		rtrim($postLine, '&');

		curl_setopt($curl, CURLOPT_URL, $url);
		curl_setopt($curl, CURLOPT_USERAGENT, $userAgent);
		curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
		if (!empty($postData)) {
			curl_setopt($curl, CURLOPT_POST, count($postData));
			curl_setopt($curl, CURLOPT_POSTFIELDS, $postLine);
		}

		if (count($ipsAvailable) > 0) {
			$ip = $ipsAvailable[time() % count($ipsAvailable)];
			curl_setopt($curl, CURLOPT_INTERFACE, $ip);
		}
		curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
		curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);

		$result = curl_exec($curl);

		curl_close($curl);

		return $result;
	}

	/**
	 * Gets post data, and returns it.
	 *
	 * @param string $var The variable you can to return
	 *
	 * @return string|null
	 */
	public static function getPost($var)
	{
		return isset($_POST[$var]) ? $_POST[$var] : null;
	}

	public static function out($text, $source = null)
	{
		global $mdb, $hostname;

		if (!is_string($text)) $text = print_r($text, true);

		if ($source == null) $source = @$_SERVER['argv'][0];
		$mdb->insert("cronlog", ['epoch' => $mdb->now(), 'server' => $hostname, 'source' =>  $source, 'text' => $text]);
		echo date('Y-m-d H:i:s') . " > $text\n";
	}

	public static function zout($text, $source = null)
	{
		global $logfile, $mdb, $uri, $hostname;

		if (!is_string($text)) $text = print_r($text, true);

		if ($source == null) $source = @$uri;
        try {
		$mdb->insert("cronlog", ['epoch' => $mdb->now(), 'server' => $hostname, 'source' =>  $source, 'text' => $text]);
        } catch (Exception $ex) {

        }

		if (!file_exists($logfile) && !is_writable(dirname($logfile))) {
			return; // Can't create the file
		}
		if (is_writable($logfile)) error_log(date("Y-m-d H:i:s") . " > $text \n", 3, $logfile);
	}

	public static function exitNow()
	{
		return date('s') == 59;
	}

	public static function availableStyles()
	{
		return ['cyborg'];
		//return ['cerulean', 'cyborg', 'journal', 'readable', 'simplex', 'slate', 'spacelab', 'united'];
	}

	public static function rankCheck($rank)
	{
		return $rank === false || $rank === null ? '-' : ((int) $rank) + 1;
	}

	public static function get3dDistance($position, $locationID, $solarSystemID = 0)
	{
		global $mdb;

		$x = $position['x'];
		$y = $position['y'];
		$z = $position['z'];

		$query = ['id' => is_numeric($locationID) ? (int) $locationID : $locationID];
		if ((int) $solarSystemID > 0) $query['solar_system_id'] = (int) $solarSystemID;
		$location = $mdb->findDoc("locations_calced", $query);
		if ($location === null && (int) $solarSystemID > 0) {
			$location = $mdb->findDoc("locations_calced", ['id' => is_numeric($locationID) ? (int) $locationID : $locationID]);
		}
		if ($location === null) return 0;

		$hasWarpPoint = (
			isset($location['WarpX']) && is_numeric($location['WarpX']) &&
			isset($location['WarpY']) && is_numeric($location['WarpY']) &&
			isset($location['WarpZ']) && is_numeric($location['WarpZ'])
		);

		if ($hasWarpPoint) {
			$distance = sqrt(
				pow((float) $location['WarpX'] - $x, 2) +
				pow((float) $location['WarpY'] - $y, 2) +
				pow((float) $location['WarpZ'] - $z, 2)
			);
			return max(0, $distance);
		}

		if (!isset($location['position']) || !is_array($location['position'])) return 0;
		$locPos = $location['position'];
		if (!isset($locPos['x']) || !isset($locPos['y']) || !isset($locPos['z'])) return 0;

		$distance = sqrt(pow($locPos['x'] - $x, 2) + pow($locPos['y'] - $y, 2) + pow($locPos['z'] - $z, 2));

		$r = (isset($location['Radius']) && is_numeric($location['Radius'])) ? (float) $location['Radius'] : 0.0;
//die("$distance , $r");
		return max(0, $distance - $r);
	}

	public static function getAuDistance($position, $locationID, $solarSystemID = 0)
	{
		$distance = self::get3dDistance($position, $locationID, $solarSystemID);

		$au = round($distance / (149597870700), 2);

		return $au;
	}

	public static function eliminateBetween($base, $delim1, $delim2)
	{
		$split1 = explode($delim1, $base);
		$split2 = explode($delim2, $base);

		if (sizeof($split1) == 2 && sizeof($split2) == 2) {
			return $split1[0] . $delim2 . $split2[1];
		} else {
			return $base;
		}
	}

	public static function sendEveMail($characterID, $subject, $message)
	{
		global $mdb;

		$mdb->insert("evemails", ['sent' => false, 'subject' =>  $subject, 'body' => $message, 'recipients' => [['recipient_id' => $characterID, 'recipient_type' => 'character']]]);
	}

	public static function getLoad()
	{
		$output = array();
		$result = exec('cat /proc/loadavg', $output);

		$split = explode(' ', $result);
		$load = $split[0];

		return number_format((float)$load, 2, '.', '');
	}

	private static $count;
	public static function counter()
	{
		return ++self::$count;
	}

	/**
	 * convert isk to usd/eur/gbp
	 * @param $totalprice
	 * @return float[]|int[]
	 */
	public static function iskToUsdEurGbp($totalprice)
	{
		// Prices are based on highest tier plex pack (20k plex)
		$usd = 16.25;
		$eur = 16.25;
		$gbp = 12.5;
		$plex = 500 * Price::getItemPrice(44992, date('Y-m-d H:i'));
		$usdVal = $plex / $usd;
		$eurVal = $plex / $eur;
		$gbpVal = $plex / $gbp;

		return array('usd' => $totalprice / $usdVal, 'eur' => $totalprice / $eurVal, 'gbp' => $totalprice / $gbpVal);
	}

	public static function statsBoxUpdate($type, $id)
	{
		global $redis;

		$s = serialize(['type' => $type, 'id' => $id]);
		$redis->sadd("queueStatsUpdated", $s);
	}

	public static function removeDQed($result, $groupByColumn, $limit)
	{
		global $mdb;

		$res = [];
		foreach ($result as $resrow) {
			if ($groupByColumn == 'characterID' || $groupByColumn == 'corporationID' || $groupByColumn == 'allianceID') {
				$dq = $mdb->findField("information", "disqualified", ['type' => $groupByColumn, 'id' => $resrow[$groupByColumn], 'cacheTime' => 86400]);
				if ($dq !== true) $res[] = $resrow;
			} else $res[] = $resrow;
			if (sizeof($res) >= $limit) break;
		}
		return $res;
	}

	public static function getRedisAvg($list, $maxCount)
	{
		global $redis;

		while ($redis->llen($list) > $maxCount) $redis->lpop($list);
		$list = $redis->lrange($list, 0, -1);
		$sum = 0;
		$c = 0;
		foreach ($list as $l) {
			$sum += $l;
			$c++;
		}
		return ($c > 0 ? (round($sum / $c, 0)) : 0);
	}

	public static function getRole($redisClient)
	{
		$info = $redisClient->rawCommand('info', 'replication');
		$lines = explode("\n", $info);
		foreach ($lines as $line) {
			if (stripos($line, 'role:') === 0) {
				$role = trim(substr($line, 5));
				return $role;
			}
		}
	}

	/**
	 * Get the user's IP address, accounting for proxies and CloudFlare
	 *
	 * @return string
	 */
	public static function getIP(): string
	{
		if (isset($_SERVER["HTTP_CF_CONNECTING_IP"])) return $_SERVER["HTTP_CF_CONNECTING_IP"];
		if (isset($_SERVER["HTTP_X_FORWARDED_FOR"])) return $_SERVER["HTTP_X_FORWARDED_FOR"];
		return $_SERVER['REMOTE_ADDR'] ?? '';
	}
}
