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
