<?php
/**
 * Vedic chart facts computed in code (not by the model).
 *
 * Moon longitude: Meeus low-precision algorithm (~0.3 deg accuracy —
 * rashi is reliable except within ~0.3 deg of a sign boundary).
 * Ayanamsa: Lahiri approximation. Lagna: standard ascendant formula
 * from local sidereal time. Dasha: Vimshottari from Moon nakshatra.
 */

function vedic_facts($dob, $tob, $coords)
{
    $rashis = array('Mesha (Aries)', 'Vrishabha (Taurus)', 'Mithuna (Gemini)',
        'Karka (Cancer)', 'Simha (Leo)', 'Kanya (Virgo)', 'Tula (Libra)',
        'Vrishchika (Scorpio)', 'Dhanu (Sagittarius)', 'Makara (Capricorn)',
        'Kumbha (Aquarius)', 'Meena (Pisces)');
    $nakshatras = array('Ashwini', 'Bharani', 'Krittika', 'Rohini', 'Mrigashira',
        'Ardra', 'Punarvasu', 'Pushya', 'Ashlesha', 'Magha', 'Purva Phalguni',
        'Uttara Phalguni', 'Hasta', 'Chitra', 'Swati', 'Vishakha', 'Anuradha',
        'Jyeshtha', 'Mula', 'Purva Ashadha', 'Uttara Ashadha', 'Shravana',
        'Dhanishta', 'Shatabhisha', 'Purva Bhadrapada', 'Uttara Bhadrapada', 'Revati');
    $lords = array('Ketu', 'Venus', 'Sun', 'Moon', 'Mars', 'Rahu', 'Jupiter', 'Saturn', 'Mercury');
    $years = array(7, 20, 6, 10, 7, 18, 16, 19, 17);

    $parts = explode('-', $dob);
    if (count($parts) !== 3) {
        return null;
    }
    list($y, $m, $d) = array_map('intval', $parts);
    $hour = 12.0;
    $has_time = false;
    if ($tob !== '' && preg_match('/^(\d{1,2}):(\d{2})/', $tob, $mm)) {
        $hour = intval($mm[1]) + intval($mm[2]) / 60.0;
        $has_time = true;
    }
    $lat = null;
    $lon = null;
    if ($coords !== '' && preg_match('/^(-?\d+\.\d+),\s*(-?\d+\.\d+)$/', $coords, $cm)) {
        $lat = floatval($cm[1]);
        $lon = floatval($cm[2]);
    }
    // Timezone: IST for India (default), rough solar offset elsewhere.
    $tz = 5.5;
    if ($lon !== null && ($lon < 68 || $lon > 98)) {
        $tz = round($lon / 15.0);
    }
    $ut = $hour - $tz;

    // Julian day
    $a = intdiv(14 - $m, 12);
    $y2 = $y + 4800 - $a;
    $m2 = $m + 12 * $a - 3;
    $jdn = $d + intdiv(153 * $m2 + 2, 5) + 365 * $y2 + intdiv($y2, 4)
        - intdiv($y2, 100) + intdiv($y2, 400) - 32045;
    $jd = $jdn + ($ut - 12) / 24.0;
    $T = ($jd - 2451545.0) / 36525.0;

    // Moon ecliptic longitude (Meeus, low precision)
    $Lp = 218.3164477 + 481267.88123421 * $T;
    $D = 297.8501921 + 445267.1114034 * $T;
    $M = 357.5291092 + 35900.0502909 * $T;
    $Mp = 134.9633964 + 477198.8675055 * $T;
    $F = 93.2720950 + 483202.0175233 * $T;
    $rad = M_PI / 180.0;
    $lon_moon = $Lp
        + 6.289 * sin($Mp * $rad)
        + 1.274 * sin((2 * $D - $Mp) * $rad)
        + 0.658 * sin(2 * $D * $rad)
        + 0.214 * sin(2 * $Mp * $rad)
        - 0.186 * sin($M * $rad)
        - 0.114 * sin(2 * $F * $rad);
    $lon_moon = fmod(fmod($lon_moon, 360.0) + 360.0, 360.0);

    // Lahiri ayanamsa (approximation)
    $ayanamsa = 23.85675 + 0.013969 * (($jd - 2451545.0) / 365.25);
    $sid = fmod($lon_moon - $ayanamsa + 360.0, 360.0);

    $rashi = $rashis[intdiv((int) floor($sid), 30)];
    $nak_idx = (int) floor($sid / (360.0 / 27.0));
    $nak = $nakshatras[$nak_idx];
    $pada = (int) floor(fmod($sid, 360.0 / 27.0) / (360.0 / 108.0)) + 1;

    // Vimshottari: balance of birth mahadasha, then walk to today.
    $lord_idx = $nak_idx % 9;
    $frac_done = fmod($sid, 360.0 / 27.0) / (360.0 / 27.0);
    $balance = $years[$lord_idx] * (1.0 - $frac_done);
    $age_years = (time() - strtotime($dob)) / (365.25 * 86400);
    $elapsed = $age_years;
    $cur = $lord_idx;
    $remaining = $balance;
    while ($elapsed > $remaining) {
        $elapsed -= $remaining;
        $cur = ($cur + 1) % 9;
        $remaining = $years[$cur];
    }
    $maha = $lords[$cur];
    // Antardasha within current mahadasha (proportional).
    $antar = $maha;
    if ($cur === $lord_idx) {
        // Birth dasha partially elapsed before birth; approximate from balance.
        $into = $years[$cur] - $balance + $elapsed;
    } else {
        $into = $elapsed;
    }
    $acc = 0.0;
    for ($i = 0; $i < 9; $i++) {
        $sub = $years[($cur + $i) % 9] * $years[$cur] / 120.0;
        if ($into < $acc + $sub) {
            $antar = $lords[($cur + $i) % 9];
            break;
        }
        $acc += $sub;
    }

    $facts = "Moon rashi: {$rashi}. Moon nakshatra: {$nak}, pada {$pada}. "
        . "Birth mahadasha: {$lords[$lord_idx]} (balance "
        . number_format($balance, 1) . " years at birth). "
        . "Current period: {$maha} mahadasha, {$antar} antardasha.";

    // Lagna (ascendant) when time + coordinates known.
    if ($has_time && $lat !== null && $lon !== null) {
        $gmst = 280.46061837 + 360.98564736629 * ($jd - 2451545.0);
        $lst = fmod(fmod($gmst + $lon, 360.0) + 360.0, 360.0);
        $eps = 23.4393 * $rad;
        $lst_r = $lst * $rad;
        $lat_r = $lat * $rad;
        $asc = atan2(cos($lst_r),
            -(sin($eps) * tan($lat_r) + cos($eps) * sin($lst_r))) / $rad;
        $asc = fmod(fmod($asc, 360.0) + 360.0, 360.0);
        $asc_sid = fmod($asc - $ayanamsa + 360.0, 360.0);
        $lagna = $rashis[intdiv((int) floor($asc_sid), 30)];
        $facts .= " Lagna (ascendant): {$lagna}.";
    }

    return $facts;
}

// ---- North Indian chart: sidereal planet signs (Meeus low precision) ----
function vedic_chart($dob, $tob, $coords)
{
    $parts = explode('-', $dob);
    if (count($parts) !== 3) {
        return null;
    }
    list($y, $m, $d) = array_map('intval', $parts);
    $hour = 12.0;
    $has_time = false;
    if ($tob !== '' && preg_match('/^(\d{1,2}):(\d{2})/', $tob, $mm)) {
        $hour = intval($mm[1]) + intval($mm[2]) / 60.0;
        $has_time = true;
    }
    $lat = null;
    $lon = null;
    if ($coords !== '' && preg_match('/^(-?\d+\.\d+),\s*(-?\d+\.\d+)$/', $coords, $cm)) {
        $lat = floatval($cm[1]);
        $lon = floatval($cm[2]);
    }
    $tz = 5.5;
    if ($lon !== null && ($lon < 68 || $lon > 98)) {
        $tz = round($lon / 15.0);
    }
    $ut = $hour - $tz;
    $a = intdiv(14 - $m, 12);
    $y2 = $y + 4800 - $a;
    $m2 = $m + 12 * $a - 3;
    $jdn = $d + intdiv(153 * $m2 + 2, 5) + 365 * $y2 + intdiv($y2, 4)
        - intdiv($y2, 100) + intdiv($y2, 400) - 32045;
    $jd = $jdn + ($ut - 12) / 24.0;
    $T = ($jd - 2451545.0) / 36525.0;
    $rad = M_PI / 180.0;
    $ayanamsa = 23.85675 + 0.013969 * (($jd - 2451545.0) / 365.25);

    // Low-precision heliocentric elements (J2000 + rate/century).
    $el = array(
        'Me' => array(0.38709927, 0.20563593, 7.00497902, 252.25032350, 77.45779628, 48.33076593,
                      0.00000037, 0.00001906, -0.00594749, 149472.67411175, 0.16047689, -0.12534081),
        'Ve' => array(0.72333566, 0.00677672, 3.39467605, 181.97909950, 131.60246718, 76.67984255,
                      0.00000390, -0.00004107, -0.00078890, 58517.81538729, 0.00268329, -0.27769418),
        'Ea' => array(1.00000261, 0.01671123, -0.00001531, 100.46457166, 102.93768193, 0.0,
                      0.00000562, -0.00004392, -0.01294668, 35999.37244981, 0.32327364, 0.0),
        'Ma' => array(1.52371034, 0.09339410, 1.84969142, -4.55343205, -23.94362959, 49.55953891,
                      0.00001847, 0.00007882, -0.00813131, 19140.30268499, 0.44441088, -0.29257343),
        'Ju' => array(5.20288700, 0.04838624, 1.30439695, 34.39644051, 14.72847983, 100.47390909,
                      -0.00011607, -0.00013253, -0.00183714, 3034.74612775, 0.21252668, 0.20469106),
        'Sa' => array(9.53667594, 0.05386179, 2.48599187, 49.95424423, 92.59887831, 113.66242448,
                      -0.00125060, -0.00050991, 0.00193609, 1222.49362201, -0.41897216, -0.28867794),
    );
    $helio = array();
    foreach ($el as $k => $e) {
        $a1 = $e[0] + $e[6] * $T;
        $ec = $e[1] + $e[7] * $T;
        $I = ($e[2] + $e[8] * $T) * $rad;
        $L = $e[3] + $e[9] * $T;
        $lp = $e[4] + $e[10] * $T;
        $om = $e[5] + $e[11] * $T;
        $M = fmod($L - $lp + 360.0, 360.0) * $rad;
        $w = ($lp - $om) * $rad;
        $omr = $om * $rad;
        // Kepler (a few iterations)
        $E = $M;
        for ($i = 0; $i < 5; $i++) {
            $E = $M + $ec * sin($E);
        }
        $xp = $a1 * (cos($E) - $ec);
        $yp = $a1 * sqrt(1 - $ec * $ec) * sin($E);
        $v = atan2($yp, $xp);
        $u = $v + $w;
        $r = sqrt($xp * $xp + $yp * $yp);
        $helio[$k] = array(
            $r * (cos($omr) * cos($u) - sin($omr) * sin($u) * cos($I)),
            $r * (sin($omr) * cos($u) + cos($omr) * sin($u) * cos($I)),
            $r * sin($u) * sin($I),
        );
    }
    $geo_lon = function ($p) use ($helio) {
        $dx = $helio[$p][0] - $helio['Ea'][0];
        $dy = $helio[$p][1] - $helio['Ea'][1];
        return fmod(atan2($dy, $dx) / (M_PI / 180.0) + 360.0, 360.0);
    };
    $sun_trop = fmod(atan2($helio['Ea'][1], $helio['Ea'][0]) / (M_PI / 180.0) + 180.0 + 360.0, 360.0);
    $planets = array(
        'Su' => $sun_trop,
        'Me' => $geo_lon('Me'),
        'Ve' => $geo_lon('Ve'),
        'Ma' => $geo_lon('Ma'),
        'Ju' => $geo_lon('Ju'),
        'Sa' => $geo_lon('Sa'),
    );
    // Moon (same low-precision series as vedic_facts).
    $Lp = 218.3164477 + 481267.88123421 * $T;
    $D = 297.8501921 + 445267.1114034 * $T;
    $M = 357.5291092 + 35900.0502909 * $T;
    $Mp = 134.9633964 + 477198.8675055 * $T;
    $F = 93.2720950 + 483202.0175233 * $T;
    $planets['Mo'] = fmod($Lp
        + 6.289 * sin($Mp * $rad) + 1.274 * sin((2 * $D - $Mp) * $rad)
        + 0.658 * sin(2 * $D * $rad) + 0.214 * sin(2 * $Mp * $rad)
        - 0.186 * sin($M * $rad) - 0.114 * sin(2 * $F * $rad) + 360.0, 360.0);
    // Rahu: mean lunar node; Ketu opposite.
    $planets['Ra'] = fmod(125.04452 - 1934.136261 * $T + 360.0, 360.0);
    $planets['Ke'] = fmod($planets['Ra'] + 180.0, 360.0);

    $out = array('planets' => array(), 'lagna' => null);
    foreach ($planets as $k => $trop) {
        $sid = fmod($trop - $ayanamsa + 360.0, 360.0);
        $out['planets'][$k] = array(
            'sign' => (int) floor($sid / 30),
            'deg' => (int) floor(fmod($sid, 30.0)),
        );
    }
    if ($has_time && $lat !== null && $lon !== null) {
        $gmst = 280.46061837 + 360.98564736629 * ($jd - 2451545.0);
        $lst = fmod(fmod($gmst + $lon, 360.0) + 360.0, 360.0);
        $eps = 23.4393 * $rad;
        $asc = atan2(cos($lst * $rad),
            -(sin($eps) * tan($lat * $rad) + cos($eps) * sin($lst * $rad))) / $rad;
        $asc_sid = fmod(fmod($asc, 360.0) - $ayanamsa + 360.0, 360.0);
        $out['lagna'] = (int) floor($asc_sid / 30);
    }
    return $out;
}
