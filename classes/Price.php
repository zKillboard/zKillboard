<?php

use cvweiss\redistools\RedisCache;

class Price
{
    public static function getSpecialPriceTypeIDs()
    {
        return [
            635, 2233, 2834, 2836, 3514, 3516, 3518, 9860, 11011, 11019, 11936, 11938, 11940,
            11942, 12478, 13202, 25560, 26840, 26842, 32207, 32209, 32788, 32790, 33395, 33397, 33673, 33675,
            34556, 34557, 34558, 34559, 34560, 35779, 35781, 36902, 42124, 42125, 42126, 42241, 42242,
            42243, 42245, 42246, 44264, 44265, 45530, 45531, 45645, 45647, 45649, 47512, 47514, 48635,
            48636, 55511, 60764, 60765, 74141, 74316, 77726, 78414, 78576, 85062, 85229, 85236, 87381,
            88001, 89807, 89808,
        ];
    }

    public static function getSpecialPrice($typeID, $date)
    {
        $price = static::getFixedPrice($typeID, $date);
        return $price !== null ? $price : static::getCalculatedPrice($typeID, $date, false);
    }

    public static function getItemPrice($typeID, $kmDate, $fetch = false, $recalc = false)
    {
        global $mdb, $redis, $esiServer;
        $typeID = (int) $typeID;

        if ($kmDate == null) {
            $kmDate = date('Y-m-d H:i');
        }
        $date = date('Y-m-d', strtotime($kmDate) - 3601); // Preserve the existing pricing day.
        // Recalculation (including snapshot generation) must use the original method.
        if (!$recalc) {
            $snapshot = $mdb->getCollection('priceSnapshots')->findOne(
                ['typeID' => $typeID],
                ['projection' => ['_id' => 0, "prices.$date" => 1]]
            );
            if (isset($snapshot['prices'][$date])) return (float) $snapshot['prices'][$date];
        }

        $categoryID = Info::getInfoField("typeID", $typeID, "categoryID");
        if ($categoryID == 91) return 0.01; // Skins are worth nothing

        $price = static::getFixedPrice($typeID, $kmDate);
        if ($price !== null) {
            return $price;
        }
        $price = static::getCalculatedPrice($typeID, $kmDate);
        if ($price !== null) {
            return $price;
        }

        if ($categoryID == 66) { // "Build" all rigs
            $price = Build::getItemPrice($typeID, $kmDate, true, true);
            if ($price > 0.01) return $price;
        }

        // Have we fetched prices for this typeID today?
        $today = date('Ymd', time() - 3601); // Back one hour because of CREST cache
        $fetchedKey = "tq:pricesFetched:$today";
        if ($fetch === true) {
            if ($redis->hGet($fetchedKey, $typeID) != true) {
                static::getCrestPrices($typeID);
            }
            $redis->hSet($fetchedKey, $typeID, true);
            $redis->expire($fetchedKey, 86400);
        }

        // Have we already determined the price for this item at this date?
        $priceKey = "tq:prices:$date";
        $price = $redis->hGet($priceKey, $typeID);
        if ($price != null && $recalc == false) {
            return $price;
        }

        $marketHistory = $mdb->findDoc('prices', ['typeID' => $typeID]);
        $mHistory = $marketHistory;
        unset($marketHistory['_id']);
        unset($marketHistory['typeID']);
        if ($marketHistory == null) {
            $marketHistory = [];
        }
        krsort($marketHistory);

        $maxSize = 34;
        $useTime = strtotime($date);
        $iterations = 0;
        $priceList = [];
        do {
            $useDate = date('Y-m-d', $useTime);
            $price = @$marketHistory[$useDate];
            if ($price != null) {
                $priceList[] = $price;
            }
            $useTime = $useTime - 86400;
            ++$iterations;
        } while (sizeof($priceList) < $maxSize && $iterations < sizeof($marketHistory));

        asort($priceList);
        if (sizeof($priceList) == $maxSize) {
            // remove 2 endpoints from each end, helps fight against wild prices from market speculation and scams
            $priceList = array_splice($priceList, 2, $maxSize - 2);
            $priceList = array_splice($priceList, 0, $maxSize - 4);
        } elseif (sizeof($priceList) > 6) {
            $priceList = array_splice($priceList, 0, sizeof($priceList) - 2);
        }
        if (sizeof($priceList) == 0) {
            $priceList[] = 0.01;
        }

        $total = 0;
        foreach ($priceList as $price) {
            $total += $price;
        }
        $avgPrice = round($total / sizeof($priceList), 2);
        
        // Don't have a decent price? Let's try to build it!
        if ($avgPrice <= 0.01) $avgPrice = Build::getItemPrice($typeID, $date, true);
        $datePrice = isset($mHistory[$date]) ? $mHistory[$date] : 0;
        if ($datePrice > 0 && $datePrice < $avgPrice) $avgPrice = $datePrice;

        $redis->hSet($priceKey, $typeID, $avgPrice);
		// If date is within the last 3 days, set expiry to 1 day, otherwise set for 1 hour
		if (strtotime($date) >= strtotime('-3 days')) {
			$redis->expire($priceKey, 86400);
		} else {
			$redis->expire($priceKey, 3600);
		}
        return $avgPrice;
    }

    protected static function getFixedPrice($typeID, $date)
    {
        // Some typeID's have hardcoded prices
        switch ($typeID) {
            case 12478: // Khumaak
            case 34559: // Conflux Element
                return 0.01; // Items that get market manipulated and abused will go here
            case 44265: // Victory Firework
                return 0.01; // Items that drop from sites will go here

            // Items that have been determined to be obnoxiously market
            // manipulated will go here
            case 55511:
                return 30_000_000; // 30m
            case 34558:
            case 34556:
            case 34560:
            case 36902:
            case 34559:
            case 34557:
            case 44264:
                return 0.01;
            case 88001:
                if ($date <= "2025-06-01") return 10_000_000_000; // 10b
                break;
            case 87381: // Sarathiel
            case 42124:
                return 45_000_000_000; // 45b
            case 42243: // Chemosh
                return 70_000_000_000;  // 70b
            case 2834: // Utu
                return 80_000_000_000; // 80b
            case 32207: // Freki
                if ($date < "2015-01-01") return 80_000_000_000; // 80b
                if ($date < "2020-01-01") return 200_000_000_000; // 200b
                return 400_000_000_000; // 400b
            case 3514: // Revenant
		        if ($date <= "2023-12-01") 
                    return 100_000_000_000; // 100b
                return 250_000_000_000; // 250b
            case 3518: // Vangel
            case 32788: // Cambion
            case 32790: // Etana
            case 11942: // Silver Magnate
            case 33673: // Whiptail
                return 100_000_000_000; // 100b
            case 35779: // Imp
            case 42246: // Caedes
                return 120_000_000_000; // 120b
            case 74141: // Geri
                if ($date < "2026-09-20") return 120_000_000_000; // 120b
                // https://forums.eveonline.com/t/517277/13
                return 145_000_000_000; // 145b
            case 2836: // Adrestia
            case 35781: // Fiend
            case 78414: // Shapash
                return 150_000_000_000; // 150b
            case 60765: // Raiju
                if ($date < "2026-01-24") return 150_000_000_000; // 150b
                // https://forums.eveonline.com/t/505136/5 (accepted in posts 6-7)
                return 455_000_000_000; // 455b
            case 33397: // Chremoas
                return 200_000_000_000; // 200b
            case 42245: // Rabisu
                if ($date < "2025-12-19") return 200_000_000_000; // 200b
                // https://forums.eveonline.com/t/503238/8
                return 875_000_000_000; // 875b
            case 45531: // Victor
                if ($date < "2026-03-22") return 230_000_000_000; // 230b
                // https://forums.eveonline.com/t/508238/5
                return 700_000_000_000; // 700b
            case 48635: // Tiamat
                if ($date < "2025-12-20") return 230_000_000_000; // 230b
                // https://forums.eveonline.com/t/503238/10 (sold in post 12)
                return 600_000_000_000; // 600b
            case 60764: // Laelaps
                if ($date < "2025-11-26") return 230_000_000_000; // 230b
                // https://forums.eveonline.com/t/501776/2
                return 800_000_000_000; // 800b
            case 85229: // Cobra
                return 250_000_000_000; // 250b
            case 97793: // Herald
                // https://forums.eveonline.com/t/522535/1 (asking-price estimate)
                return 250_000_000_000; // 250b
            case 97904: // Penitence
                // https://forums.eveonline.com/t/522535/1 (asking-price estimate)
                return 500_000_000_000; // 500b
            case 47512: // 'Moreau' Fortizar
            case 45647: // Caiman
                return 60_000_000_000; // 60b 
            case 89807: // Anhinga
                return 450_000_000_000; // 450b
            case 45649: // Komodo
                return 550_000_000_000; // 550b 
            case 9860: // Polaris
            case 11019: // Cockroach
                return 1_000_000_000_000; // 1 trillion, rare dev ships
            case 85236: // Python
                return 1_250_000_000_000; // 1.25 trillion
            case 42241: // Molok
                if ($date <= "2019-07-01") return 350_000_000_000; // 350b 
                return 650_000_000_000; // 650b
            case 45645: // Loggerhead
                if ($date < "2026-05-25") return 35_000_000_000; // 35b
                // https://forums.eveonline.com/t/504718/12 (sold in post 15; asking-price estimate)
                return 52_000_000_000; // 52b
            case 3516: // Malice
                if ($date < "2026-02-09") return 80_000_000_000; // 80b
                // https://forums.eveonline.com/t/506338/1 (sold listing; listing date and asking-price estimate)
                return 425_000_000_000; // 425b
            case 33675: // Chameleon
                if ($date < "2026-01-05") return 150_000_000_000; // 150b
                // https://forums.eveonline.com/t/503238/1 (sold in post 35; asking-price estimate)
                return 600_000_000_000; // 600b
            case 45530: // Virtuoso
                if ($date < "2025-07-24") return 150_000_000_000; // 150b
                // https://forums.eveonline.com/t/494037/1 (sold listing; listing date and asking-price estimate)
                return 400_000_000_000; // 400b
            case 48636: // Hydra
                if ($date < "2025-12-31") return 150_000_000_000; // 150b
                // https://forums.eveonline.com/t/503238/29 (reported hull sale; report date)
                return 475_000_000_000; // 475b
            case 74316: // Bestla
                if ($date < "2024-11-24") return 150_000_000_000; // 150b
                // https://forums.eveonline.com/t/469177/1 (reported sales; listing date)
                return 235_000_000_000; // 235b
            case 85062: // Sidewinder
                if ($date < "2026-04-15") return 200_000_000_000; // 200b
                // https://forums.eveonline.com/t/509406/14 (sold in post 15; asking-price estimate)
                return 235_000_000_000; // 235b
            case 89808: // Skua
                if ($date < "2026-04-19") return 230_000_000_000; // 230b
                // https://forums.eveonline.com/t/509406/15 (sold in post 16; asking-price estimate)
                return 235_000_000_000; // 235b
            case 77726: // Cybele
                if ($date < "2026-04-15") return 230_000_000_000; // 230b
                // https://forums.eveonline.com/t/509406/15 (listing date and asking-price estimate; closing date unknown)
                return 330_000_000_000; // 330b
            case 42125: // Vendetta
                if ($date < "2026-03-09") return 120_000_000_000; // 120b
                // https://forums.eveonline.com/t/507360/1 (sold in post 3; asking-price estimate)
                return 235_000_000_000; // 235b
            case 78576: // Azariel (Angel Titan)
                if ($date < "2026-05-18") return 750_000_000_000; // 750b
                // https://forums.eveonline.com/t/479236/97 (sold listing; listing date and asking-price estimate)
                return 500_000_000_000; // 500b
            case 42126: // Vanquisher
                if ($date < "2025-11-06") return 650_000_000_000; // 650b
                // https://forums.eveonline.com/t/500305/3 (sold in post 7; asking-price estimate)
                return 700_000_000_000; // 700b
            case 33395: // Moracha
                if ($date < "2025-03-11") return 500_000_000_000; // 500b
                // https://forums.eveonline.com/t/478973/2 (sold in post 5; bid-based estimate)
                return 900_000_000_000; // 900b
            case 32209: // Mimir
                if ($date < "2023-11-02") return 100_000_000_000; // 100b
                // https://forums.eveonline.com/t/424301/16 (reported sale)
                return 320_000_000_000; // 320b
            // Rare cruisers
            case 11940: // Gold Magnate
		    if ($date <= "2020-01-25") return 500_000_000; // 500b
		    return 3_400_000_000_000;	// 3.2t
            case 635: // Opux Luxury Yacht
            case 11011: // Guardian-Vexor
            case 25560: // Opux Dragoon Yacht
                return 500_000_000_000; // 500b
                // Rare battleships
            case 13202: // Megathron Federate Issue
            case 11936: // Apocalypse Imperial Issue
            case 11938: // Armageddon Imperial Issue
            case 26842: // Tempest Tribal Issue
                return 750_000_000_000; // 750b
            case 26840: // Raven State Issue
                return 2_500_000_000_000; // 2.5t
            case 47514: // 'Horizon' Fortizar
                return 60_000_000_000; // Too much market bugginess, hardcoding price
            case 42242: // Dagon
                return 60_000_000_000; // 60B
        }

        // Some groupIDs have prices based on their group
        $groupID = Info::getGroupID($typeID);
        switch ($groupID) {
            case 30: // Titans
            case 659: // Supercarriers
                $p = Build::getItemPrice($typeID, $date);
                if ($p > 1) return $p; 
                return;
            case 29: // Capsules
                return 10_000; // 10k
            case 4513: // Mordunium
            case 4759: // Griemeer
                return 200;
        }

        return;
    }

    public static function getCalculatedPrice($typeID, $date, $fetch = true)
    {
        switch ($typeID) {
            case 2233: // Gantry
                $gantry = self::getItemPrice(3962, $date, $fetch);
                $nodes = self::getItemPrice(2867, $date, $fetch);
                $modules = self::getItemPrice(2871, $date, $fetch);
                $mainframes = self::getItemPrice(2876, $date, $fetch);
                $cores = self::getItemPrice(2872, $date, $fetch);
                $total = $gantry + (($nodes + $modules + $mainframes + $cores) * 8);

                return $total;
        }

        return;
    }

    public static function getCrestPrices($typeID)
    {
        global $mdb, $redis, $esiServer;

        $marketHistory = $mdb->findDoc('prices', ['typeID' => $typeID]);
        if ($marketHistory === null) {
            $marketHistory = ['typeID' => $typeID];
            $mdb->getCollection('prices')->updateOne(['typeID' => $typeID], ['$setOnInsert' => $marketHistory], ['upsert' => true]);
        }

        $url = "$esiServer/markets/10000002/history/?type_id=$typeID";
        $raw = "";
        $guzzler = new Guzzler(1);
        $guzzler->call($url,
            function($guzzler, $params, $content) use (&$raw) {
                $raw = $content;
            },
            function($guzzler, $params, $ex) {
                Util::out("Market history fetch failed for " . $params['uri'] . " with http code " . $ex->getCode());
            });
        $guzzler->finish();
        $json = json_decode($raw, true);
        if (!is_array($json)) $json = [];
        usleep(100000);

        foreach ($json as $row) {
            $avgPrice = $row['average'];
            $date = substr($row['date'], 0, 10);
            if (isset($marketHistory[$date])) {
                continue;
            }
            $mdb->set('prices', ['typeID' => $typeID], [$date => $avgPrice]);
        }
        if (sizeof($json) == 0) {
            $key = "zkb:market:" . date('H');
            $market = RedisCache::get($key);
            if ($market == null) {
                $raw = "";
                $guzzler->call("$esiServer/markets/prices/",
                    function($guzzler, $params, $content) use (&$raw) {
                        $raw = $content;
                    },
                    function($guzzler, $params, $ex) {
                        Util::out("Market prices fetch failed for " . $params['uri'] . " with http code " . $ex->getCode());
                    });
                $guzzler->finish();
                $market = json_decode($raw, true);
                if (!is_array($market)) return;
                RedisCache::set($key, $market, 3600);
            }
            $date = date('Y-m-d');
            foreach ($market as $item) {
                if (($item['type_id'] ?? null) == $typeID) {
                    $price = @$item['average_price'];
                    if ($price > 0) $mdb->set('prices', ['typeID' => $typeID], [$date => $price]);
                }
            }
        }
    }

    private static function getMedian($array, $volumeField, $priceField) {
        //if (sizeof($array) == 0) throw new Exception('array has no entries');
        if (sizeof($array) == 0) return -1;

        // Sort by price
        usort($array, function($a, $b) use ($priceField) { return $a[$priceField] <=> $b[$priceField]; });

        $totalVolume = 0;
        foreach ($array as $entry) {
            $totalVolume += $entry[$volumeField];
        }
        $median = $totalVolume / 2;

        $price1 = self::getIndexValue($array, floor($median), $volumeField, $priceField);
        if (is_int($median)) return $price1;

        $price2 = self::getIndexValue($array, ceil($median), $volumeField, $priceField);
        return (($price1 + $price2) / 2);
    }

    private static function getIndexValue($array, $index, $indexField, $field) {
        $index_sum = 0;
        foreach ($array as $entry) {
            $index_sum += $entry[$indexField];
            if ($index <= $index_sum) {
                return $entry[$field];
            }
        }
        return $array[sizeof($array) - 1][$field];
    }
}
