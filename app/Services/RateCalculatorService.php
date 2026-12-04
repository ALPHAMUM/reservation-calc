<?php

namespace App\Services;

class RateCalculatorService
{
    /** Extra person charge (villa 5th+, suite 9th+) — same for weekdays and weekends */
    public const EXTRA_PERSON_CHARGE = 3700;

    protected $settings;

    public function __construct(SettingsService $settingsService)
    {
        $this->settings = $settingsService->getSettings();
    }

    public function getPassThroughRates(array $passenger)
    {
        $acc = 0;
        $accDates = [];
        $air = 0;
        $han = 0;
        $avi = 0;
        $env = 0;

        foreach ($passenger['rate'] ?? [] as $r) {
            $val = (float) ($r['val'] ?? 0);
            $desc = strtolower($r['desc'] ?? '');
            $date = $r['date'] ?? null;

            if (str_contains($desc, 'airfare')) {
                $air += $val;
            } elseif (str_contains($desc, 'hangar')) {
                $han += $val;
            } elseif (str_contains($desc, 'aviation') || str_contains($desc, 'aof') || str_contains($desc, 'passenger service charge')) {
                $avi += $val;
            } elseif (str_contains($desc, 'environmental')) {
                $env += $val;
            } else {
                if ($date) {
                    $acc += $val;
                    $accDates[$date] = [
                        'val' => $val,
                        'breakdown' => [
                            'gross_share' => $val,
                            'is_discounted' => false,
                            'is_infant' => false,
                            'divisor' => 1,
                            'base' => $val,
                            'discount' => 0,
                            'sc' => 0,
                            'vat' => 0
                        ]
                    ];
                }
            }
        }

        return [
            'acc' => $acc,
            'acc_dates' => $accDates,
            'air' => $air,
            'han' => $han,
            'avi' => $avi,
            'env' => $env,
            'is_employee' => false,
            'base_pax' => 1
        ];
    }

    public function calculatePassengerRates(
        array $passenger,
        $paxIndex = 0,
        $roomType = '',
        $totalBillable = 1,
        $occupantIndex = null
    ) {
        if ($occupantIndex === null) {
            $occupantIndex = $paxIndex;
        }
        $gstType = strtolower($passenger['gstType'] ?? $passenger['gsttype'] ?? '');
        $passengerName = (string) ($passenger['gstName'] ?? $passenger['guestName'] ?? $passenger['gstname'] ?? $passenger['guestname'] ?? $passenger['custName'] ?? $passenger['custname'] ?? $passenger['customer'] ?? '');
        $rateMetadata = strtoupper($passenger['rate_metadata'] ?? '');
        $dbRate = null;
        try {
            $rCodeRaw = $passenger['rateCode'] ?? $passenger['rate_code'] ?? '';
            $rCode = is_string($rCodeRaw) ? strtoupper(trim($rCodeRaw)) : (is_numeric($rCodeRaw) ? strval($rCodeRaw) : '');

            $searchTerms = [];
            if ($rCode !== '') {
                $searchTerms[] = $rCode;
            }
            if ($rateMetadata !== '') {
                foreach (explode('|', $rateMetadata) as $term) {
                    $searchTerms[] = trim($term);
                }
            }
            $searchTerms = array_unique(array_filter($searchTerms));
            if (!empty($searchTerms)) {
                $dbRate = \App\Models\Rate::whereIn('rate_code', $searchTerms)->first();
            }
        } catch (\Throwable $e) {
            // Silently fail if DB table is not ready or any other DB error
            $dbRate = null;
        }
        $age = null;
        if (isset($passenger['age']) && $passenger['age'] !== '' && $passenger['age'] !== null) {
            $age = (int) $passenger['age'];
        }

        $isInfant = str_contains($gstType, 'infant');
        // Age-based infant detection: age < 2 identifies as infant
        if ($age !== null && $age >= 0 && $age < 2) {
            $isInfant = true;
        }
        // DOB-based fallback: if no age set, calculate from dateOfBirth
        if (!$isInfant && isset($passenger['dateOfBirth']) && $passenger['dateOfBirth'] !== '' && $passenger['dateOfBirth'] !== null) {
            try {
                $dob = new \DateTime($passenger['dateOfBirth']);
                $today = new \DateTime();
                $ageFromDob = (int) $today->diff($dob)->y;
                if ($ageFromDob < 2) {
                    $isInfant = true;
                }
            } catch (\Exception $e) {
                // Ignore invalid date
            }
        }

        $isMember = false;
        $isEmployee = false;
        $hasPrivCard = false;

        $custName = strtoupper($passenger['custName'] ?? $passenger['custname'] ?? $passenger['customer'] ?? '');

        $isOthers = false;
        // Always treat Spouse and Dependent as Members for airfare and fees
        if ($gstType === 'member' || str_starts_with($gstType, 'member')) {
            $isMember = true;
        } elseif ($gstType === 'spouse' || $gstType === 'dependent') {
            $isMember = true;
        } elseif (
            $gstType === 'employee' || 
            str_contains($gstType, 'employee') ||
            (isset($passenger['rate_metadata']) && str_contains(strtoupper($passenger['rate_metadata']), 'EMPLOYEE')) ||
            str_contains($custName, 'ALPHALAND EMPLOYEE')
        ) {
            $isEmployee = true;
        } elseif (str_contains($gstType, 'others') || str_contains($gstType, 'authorized') || str_contains($gstType, 'priest') || str_contains($gstType, 'contractor')) {
            $isOthers = true;
            $isMember = true; // Treat authorized personnel as members for fee purposes
        }

        $privCardStr = strtolower(trim((string) ($passenger['privCard'] ?? '')));
        if ($privCardStr === 'senior citizen' || $privCardStr === 'pwd' || str_contains($gstType, 'senior') || str_contains($gstType, 'pwd')) {
            $hasPrivCard = true;
        }

        $hasVillaSc = isset($passenger['sc_target_villa']) ? (bool) $passenger['sc_target_villa'] : $hasPrivCard;
        $hasAirSc   = isset($passenger['sc_target_air'])   ? (bool) $passenger['sc_target_air']   : $hasPrivCard;

        $acc = 0;
        $accDates = [];
        $isVilla = $this->isVillaUnit($roomType, $rateMetadata);

        // Villa: 5th+ row (index 4+); suite: 9th+ row (index 8+). Uses occupant row order (matches export blocks).
        $basePax = $isVilla ? 4 : 8;
        $isExtra = $occupantIndex >= $basePax;

        // Divisor is the total billable pax, but capped at the unit capacity for the "base" share
        $divisor = min($totalBillable, $basePax);
        if ($divisor < 1)
            $divisor = 1;

        $fvnApplied = false;
        foreach ($passenger['rate'] ?? [] as $idx => $r) {
            $v = (float) ($r['val'] ?? 0);
            $d = strtolower($r['desc'] ?? '');
            $date = $r['date'] ?? null;

            if (
                $date && !str_contains($d, 'airfare') &&
                !str_contains($d, 'hangar') &&
                !str_contains($d, 'aviation') &&
                !str_contains($d, 'environmental')
            ) {

                $dateRate = 0;
                $breakdown = [
                    'gross_share' => 0,
                    'is_discounted' => false,
                    'is_infant' => $isInfant,
                    'divisor' => $divisor,
                    'base' => 0,
                    'discount' => 0,
                    'sc' => 0,
                    'vat' => 0
                ];

                $isFVN = false;
                $unitRate = 0;
                $originalVal = (float) ($r['val'] ?? 0);
                $isVillaCode = (round($originalVal, 2) == 0.01);
                $isSuiteCode = (round($originalVal, 2) == 0.02);

                if (!$isInfant) {
                    $grossAmount = 0;

                    // Check if original daily rate value matches the DB rate's extra occupant rate
                    $matchesExtra = false;
                    $matchedDbRate = $dbRate;
                    if ($matchedDbRate) {
                        $extraVal = (float) $matchedDbRate->rate_extra;
                        if (abs($originalVal - $extraVal) < 0.05) {
                            $matchesExtra = true;
                        }
                    }

                    if (!$matchesExtra) {
                        try {
                            $isResMember = $isMember;
                            if ($dbRate) {
                                $isResMember = str_starts_with($dbRate->rate_code, 'M') || 
                                               str_contains($dbRate->rate_code, '-M-') || 
                                               str_contains($dbRate->rate_code, 'KEY-');
                            }
                            $altRate = \App\Models\Rate::where('type', $isVilla ? 'villa' : 'suite')
                                ->where('rate_code', 'like', ($isResMember ? 'M' : 'G') . '%')
                                ->where('rate_extra', '>=', $originalVal - 0.05)
                                ->where('rate_extra', '<=', $originalVal + 0.05)
                                ->first();
                            if ($altRate) {
                                $matchedDbRate = $altRate;
                                $matchesExtra = true;
                            }
                        } catch (\Throwable $e) {
                            // Silently ignore database errors
                        }
                    }

                    if ($matchedDbRate && $matchesExtra) {
                        if (!$isExtra) {
                            $baseVal = (float)$matchedDbRate->rate_value;
                            $roundedBase = round($baseVal, 2);
                            if ($roundedBase == 0.01 || $roundedBase == 0.02) {
                                // Preserve 0.01 (1 FVN) vs 0.02 (1.5 FVN)
                                $unitRate = $roundedBase;
                                $isFVN = true;
                                $fvnApplied = true;
                                $grossAmount = $roundedBase;
                            } else {
                                $grossAmount = $baseVal;
                            }
                        } else {
                            $extraVal = (float)$matchedDbRate->rate_extra;
                            $grossAmount = ($extraVal > 100) ? $extraVal : self::EXTRA_PERSON_CHARGE;
                        }
                    } else {
                        if (!$isExtra) {
                            // 1. Magic numbers: always honor if sent by API
                            //    Preserve the original value: 0.01 = 1 FVN, 0.02 = 1.5 FVN
                            if ($originalVal == 0.01 || $originalVal == 0.02) {
                                $unitRate = $originalVal; // Keep the original marker (0.01 or 0.02)
                                $isFVN = true;
                                $fvnApplied = true;
                            }
                            // 2. Automatic detection from metadata only on Day 1 (unreachable via branch above, kept for safety)
                            elseif ($idx === 0 && !$fvnApplied && ($originalVal == 0.01 || $originalVal == 0.02)) {
                                $rCodeRaw = $passenger['rateCode'] ?? $passenger['rate_code'] ?? '';
                                $rCode = is_string($rCodeRaw) ? strtoupper($rCodeRaw) : '';

                                $rNameRaw = $passenger['rate'] ?? '';
                                $rName = is_string($rNameRaw) ? strtoupper($rNameRaw) : '';

                                if (
                                    str_contains($rateMetadata, 'KEY-VILLA') || str_contains($rName, 'KEY-VILLA') ||
                                    str_contains($rateMetadata, '.01') || $rCode === '.01' ||
                                    str_contains($rateMetadata, 'KEY-SUITE') || str_contains($rName, 'KEY-SUITE') ||
                                    str_contains($rateMetadata, '.02') || $rCode === '.02'
                                ) {
                                    $unitRate = $originalVal; // Keep the original marker (0.01 or 0.02)
                                    $isFVN = true;
                                    $fvnApplied = true;
                                }
                            }
                            if (!$isFVN) {
                                // Always trust the API value, even if it's 0.00
                                $grossAmount = $originalVal;
                            } else {
                                $grossAmount = $unitRate;
                            }
                        } else {
                            // Villa 5th+ / suite 9th+: when API sends an accommodation value, use flat extra charge
                            $grossAmount = $this->resolveExtraPersonGross($originalVal, $isVilla);
                        }
                    }

                    if (!$isFVN) {
                        $breakdown['gross_share'] = $grossAmount;

                        if ($hasVillaSc) {
                            $scSettings  = $this->settings['discounts']['sc_pwd'] ?? [];
                            $removeVat   = $scSettings['remove_vat'] ?? true;
                            $applyDisc   = $scSettings['apply_discount'] ?? true;
                            $discPercent = $applyDisc ? (float) ($scSettings['additional_discount_percent'] ?? 20) : 0.0;
                            $vatRate     = (float) ($this->settings['discounts']['vat_rate'] ?? 12);

                            $breakdown['is_discounted'] = true;
                            $baseForDisc = $removeVat ? ($grossAmount / (1 + ($vatRate / 100))) : $grossAmount;
                            $discount    = $baseForDisc * ($discPercent / 100);
                            $netBase     = $baseForDisc - $discount;
                            $sc          = $netBase * 0.1;

                            $breakdown['base']     = $baseForDisc;
                            $breakdown['discount'] = $discount;
                            $breakdown['sc']       = $sc;
                            $dateRate              = $netBase + $sc;
                        } else {
                            $vatRate = (float) ($this->settings['discounts']['vat_rate'] ?? 12);
                            $base    = $grossAmount / (1 + ($vatRate / 100));
                            $sc      = $base * 0.1;
                            $vat     = $base * ($vatRate / 100);

                            $breakdown['base'] = $base;
                            $breakdown['sc'] = $sc;
                            $breakdown['vat'] = $vat;
                            $dateRate = $grossAmount;
                        }
                    } else {
                        $dateRate = $unitRate;
                        $breakdown['gross_share'] = $unitRate;
                        // Populate minimal breakdown to prevent "empty" modal
                        $breakdown['base'] = $unitRate;
                    }
                }

                if ($isFVN) {
                    $breakdown['is_fvn'] = true;
                    $breakdown['fvn_rate'] = $unitRate;
                }

                if (!$isFVN) {
                    $acc += $dateRate;
                }
                $accDates[$date] = [
                    'val' => $dateRate,
                    'breakdown' => $breakdown
                ];
            }
        }

        // Airfare Calculation
        $airfare = 0;
        $airRegular = 0;
        $airSc = 0;
        $rtFareRegNonVat = 0;
        $rtFareScNonVat = 0;
        $airCalc = [];

        // Detect flight legs from arrPort and depPort (options: Manila, Clark), with fallback to metadata/remarks
        $flightLegs = $this->resolveFlightLegs($passenger);
        $isClark = $flightLegs['is_clark_only'];
        $leg1Code = $flightLegs['arr_is_clark'] ? 'CRK - BSI' : 'MNL - BSI';
        $leg2Code = $flightLegs['dep_is_clark'] ? 'BSI - CRK' : 'BSI - MNL';
        $routeSummary = $leg1Code . ' / ' . $leg2Code;
        $checkInDate = $passenger['arrdt'] ?? $passenger['arrDt'] ?? null;
        $vatRate = (float) ($this->settings['discounts']['vat_rate'] ?? 12);
        $canUseLegacy = $this->isLegacyOptionAvailable($checkInDate);
        $requestedRateMode = strtolower(trim((string) ($passenger['rate_mode'] ?? request('rate_mode', 'new'))));
        $useLegacySetup = $canUseLegacy && ($requestedRateMode === 'old');
        $legacyCfg = $this->settings['legacy_setup'] ?? [];

        $newAirRegular = 0.0;
        $newAirSc = 0.0;
        $newRtRegNonVat = 0.0;
        $newRtScNonVat = 0.0;

        $oldAirRegular = 0.0;
        $oldAirSc = 0.0;
        $oldRtRegNonVat = 0.0;
        $oldRtScNonVat = 0.0;

        $isAirfareExempt = isset($passenger['rate_metadata']) && str_contains(strtoupper($passenger['rate_metadata']), 'AIRFARE:EXEMPT');

        if (!$isInfant && !$isAirfareExempt) {
            $passengerClass = $isEmployee ? 'employee' : ($isMember ? 'member' : 'guest');
            if ($isOthers) {
                $passengerClass = 'others';
            }

            $isPeak = false;
            $matchedPeakPeriod = null;
            if ($checkInDate) {
                $checkInTime = strtotime(substr(trim($checkInDate), 0, 10));
                $peakPeriods = $this->settings['promo_rates']['peak_periods'] ?? [];
                foreach ($peakPeriods as $period) {
                    $peakStart = !empty($period['start']) ? strtotime($period['start']) : null;
                    $peakEnd = !empty($period['end']) ? strtotime($period['end'] . ' 23:59:59') : null;
                    if ($peakStart && $peakEnd && $checkInTime >= $peakStart && $checkInTime <= $peakEnd) {
                        $isPeak = true;
                        $matchedPeakPeriod = $period;
                        break;
                    }
                }
            }

            $scSettings  = $this->settings['discounts']['sc_pwd'] ?? [];
            $removeVat   = $scSettings['remove_vat'] ?? true;
            $applyDisc   = $scSettings['apply_discount'] ?? true;
            $discPercent = $applyDisc ? (float) ($scSettings['additional_discount_percent'] ?? 20) : 0.0;

            // 1. Compute Old Rate (Legacy) Airfare values
            $legacyClass = $isEmployee ? 'employee' : ($isMember || $isOthers ? 'member' : 'guest');
            $useOldPromo = !empty($legacyCfg['use_promo']) && !$isPeak;
            if ($useOldPromo) {
                $legacyAmt = (float) ($legacyCfg['promo_' . $legacyClass] ?? ($legacyClass === 'member' ? 4200 : ($legacyClass === 'employee' ? 2800 : 6200)));
            } else {
                $legacyAmt = (float) ($legacyCfg['base_' . $legacyClass] ?? ($legacyClass === 'member' ? 5600 : ($legacyClass === 'employee' ? 2800 : 12320)));
            }
            $oldAirRegular = $legacyAmt;
            $oldRtRegNonVat = round($legacyAmt / (1 + ($vatRate / 100)), 2);
            $oldScAmt = $removeVat ? ($legacyAmt / (1 + ($vatRate / 100))) : $legacyAmt;
            if ($discPercent > 0 && $legacyClass === 'guest' && $isPeak) {
                $oldScAmt = $oldScAmt * (1 - ($discPercent / 100));
            }
            $oldAirSc = round($oldScAmt, 2);
            $oldRtScNonVat = $oldAirSc;

            // 2. Compute New Rate (Sectoral) Airfare values
            if ($flightLegs['has_arr_port'] || $flightLegs['has_dep_port']) {
                $usePromo = false;
                $promoSettings = $this->settings['promo_rates'] ?? [];
                if (!empty($promoSettings['active']) && $checkInDate && !$isPeak) {
                    $checkInTime = strtotime($checkInDate);
                    $promoStart = !empty($promoSettings['start_date']) ? strtotime($promoSettings['start_date']) : null;
                    $promoEnd = !empty($promoSettings['end_date']) ? strtotime($promoSettings['end_date']) : null;

                    $inPromoRange = true;
                    if ($promoStart && $checkInTime < $promoStart) {
                        $inPromoRange = false;
                    }
                    if ($promoEnd && $checkInTime > $promoEnd) {
                        $inPromoRange = false;
                    }
                    if ($inPromoRange) {
                        $usePromo = true;
                    }
                }

                if ($usePromo) {
                    $promoAmt = (float) ($this->settings['promo_rates'][$passengerClass] ?? 0);
                    $newAirRegular = $promoAmt;
                    $newRtRegNonVat = round($promoAmt / (1 + ($vatRate / 100)), 2);
                    $scAmt = $removeVat ? ($promoAmt / (1 + ($vatRate / 100))) : $promoAmt;
                    if ($discPercent > 0 && $passengerClass === 'guest' && $isPeak) {
                        $scAmt = $scAmt * (1 - ($discPercent / 100));
                    }
                    $newAirSc = round($scAmt, 2);
                    $newRtScNonVat = $newAirSc;
                } else {
                    $airCalc = $this->calculateSectoralAirfareBreakdown($passenger, $passengerClass, $checkInDate, $isPeak, $matchedPeakPeriod);
                    $newRtRegNonVat = $airCalc['rt_fare_reg_non_vat'];
                    $newRtScNonVat  = $airCalc['rt_fare_sc_non_vat'];
                    $newAirRegular  = $airCalc['air_regular'];
                    $newAirSc       = $airCalc['air_sc'];
                }
            }

            if ($useLegacySetup) {
                $airRegular      = $oldAirRegular;
                $airSc           = $oldAirSc;
                $rtFareRegNonVat = $oldRtRegNonVat;
                $rtFareScNonVat  = $oldRtScNonVat;
            } else {
                $airRegular      = $newAirRegular;
                $airSc           = $newAirSc;
                $rtFareRegNonVat = $newRtRegNonVat;
                $rtFareScNonVat  = $newRtScNonVat;
            }

            $airfare = ($hasAirSc && !$isEmployee) ? $airSc : $airRegular;
        }

        // Determine classification for fee application
        $paxClass = 'guest';
        if ($isEmployee) {
            $paxClass = 'employee';
        } elseif ($isMember) {
            $paxClass = 'member';
        } elseif ($isInfant) {
            $paxClass = 'infant';
        }

        // Hangar Fee
        $hangar = 0;
        $hangarSettings = $this->settings['fees']['hangar'] ?? [];
        $hangarApplies = $hangarSettings['apply_to'] ?? ['member', 'guest'];
        
        // Ensure $hangarApplies is always an array for in_array
        if (!is_array($hangarApplies)) {
            $hangarApplies = ['member', 'guest'];
        }

        if (in_array($paxClass, $hangarApplies)) {
            $hangar = (float) ($hangarSettings['amount'] ?? 400);
        }

        // AOF Fee (Step 3: Determine Applicable AOF by route, membership type, and Senior/PWD status)
        $aof = 0;
        $aofRegular = 0;
        $aofSc = 0;
        $aofRegNonVat = 0;
        $aofScNonVat = 0;
        $aofSettings = $this->settings['fees']['aof'] ?? [];
        $aofApplies = $aofSettings['apply_to'] ?? ['member', 'guest'];
        
        if (!is_array($aofApplies)) {
            $aofApplies = ['member', 'guest'];
        }

        $newAofRegular = 0.0;
        $newAofSc = 0.0;
        $newAofRegNonVat = 0.0;
        $newAofScNonVat = 0.0;

        $oldAofRegular = 0.0;
        $oldAofSc = 0.0;
        $oldAofRegNonVat = 0.0;
        $oldAofScNonVat = 0.0;

        $isAirfareExempt = isset($passenger['rate_metadata']) && str_contains(strtoupper($passenger['rate_metadata']), 'AIRFARE:EXEMPT');
        if (!$isInfant && !$isAirfareExempt && in_array($paxClass, $aofApplies)) {
            $legacyAofAmt = $this->calculateLegacyAof($checkInDate);
            $oldAofRegNonVat = round($legacyAofAmt / (1 + ($vatRate / 100)), 2);
            $oldAofScNonVat  = $legacyAofAmt;
            $oldAofRegular   = $legacyAofAmt;
            $oldAofSc        = $legacyAofAmt;

            $aofCalc = $this->calculateAofBreakdown($checkInDate, $paxClass, $isClark);
            $newAofRegNonVat = $aofCalc['aof_reg_non_vat'];
            $newAofScNonVat  = $aofCalc['aof_sc_non_vat'];
            $newAofRegular   = $aofCalc['avi_regular'];
            $newAofSc        = $aofCalc['avi_sc'];

            if ($useLegacySetup) {
                $aofRegNonVat = $oldAofRegNonVat;
                $aofScNonVat  = $oldAofScNonVat;
                $aofRegular   = $oldAofRegular;
                $aofSc        = $oldAofSc;
                $aof          = $oldAofRegular;
            } else {
                $aofRegNonVat = $newAofRegNonVat;
                $aofScNonVat  = $newAofScNonVat;
                $aofRegular   = $newAofRegular;
                $aofSc        = $newAofSc;
                $aof          = ($hasAirSc && !$isEmployee) ? $aofSc : $aofRegular;
            }
        }

        // Environmental Fee
        $env = 0;
        $envSettings = $this->settings['fees']['environmental'] ?? [];
        $envApplies = $envSettings['apply_to'] ?? ['guest'];
        
        if (!is_array($envApplies)) {
            $envApplies = ['guest'];
        }

        if (in_array($paxClass, $envApplies)) {
            $env = (float) ($envSettings['amount'] ?? 200);
        }

        // When occupant is infant and name contains 'dependent' (case-insensitive) via Regex, remove the environmental fee
        if ($isInfant && preg_match('/dependent/i', $passengerName)) {
            $env = 0;
        }

        $isScActive = ($hasAirSc && !$isEmployee);
        $activeRtNonVat = $isScActive ? $rtFareScNonVat : $rtFareRegNonVat;
        $activeAofNonVat = $isScActive ? $aofScNonVat : $aofRegNonVat;
        $activeNonVatTotal = round($activeRtNonVat + $activeAofNonVat, 2);
        $activeVat = $isScActive ? 0.00 : round(($airfare + $aof) - $activeNonVatTotal, 2);

        $leg1Reg = (float) ($airCalc['leg1_reg'] ?? ($flightLegs['has_arr_port'] ? round($rtFareRegNonVat / 2, 0) : 0));
        $leg2Reg = (float) ($airCalc['leg2_reg'] ?? ($flightLegs['has_dep_port'] ? ($rtFareRegNonVat - $leg1Reg) : 0));
        $leg1Sc  = (float) ($airCalc['leg1_sc'] ?? ($flightLegs['has_arr_port'] ? round($rtFareScNonVat / 2, 0) : 0));
        $leg2Sc  = (float) ($airCalc['leg2_sc'] ?? ($flightLegs['has_dep_port'] ? ($rtFareScNonVat - $leg1Sc) : 0));
        $leg1RegVat = (float) ($airCalc['leg1_reg_vat'] ?? ($flightLegs['has_arr_port'] ? round($leg1Reg * (1 + ($vatRate / 100)), 0) : 0));
        $leg2RegVat = (float) ($airCalc['leg2_reg_vat'] ?? ($flightLegs['has_dep_port'] ? round($leg2Reg * (1 + ($vatRate / 100)), 0) : 0));
        $leg1ScVat  = (float) ($airCalc['leg1_sc_vat'] ?? $leg1Sc);
        $leg2ScVat  = (float) ($airCalc['leg2_sc_vat'] ?? $leg2Sc);

        return [
            'acc' => $acc,
            'acc_dates' => $accDates,
            'air' => $airfare,
            'air_regular' => $airRegular,
            'air_sc' => $airSc,
            'han' => $hangar,
            'avi' => $aof,
            'avi_regular' => $aofRegular,
            'avi_sc' => $aofSc,
            'env' => $env,
            'is_employee' => $isEmployee,
            'base_pax' => $basePax,
            'air_breakdown' => [
                'can_use_legacy' => $canUseLegacy,
                'is_legacy_setup' => $useLegacySetup,
                'legacy_end_date' => $legacyCfg['end_date'] ?? '',
                'new_mode' => [
                    'air_regular' => $newAirRegular,
                    'air_sc' => $newAirSc,
                    'rt_reg_non_vat' => $newRtRegNonVat,
                    'rt_sc_non_vat' => $newRtScNonVat,
                    'avi_regular' => $newAofRegular,
                    'avi_sc' => $newAofSc,
                    'aof_reg_non_vat' => $newAofRegNonVat,
                    'aof_sc_non_vat' => $newAofScNonVat,
                ],
                'old_mode' => [
                    'air_regular' => $oldAirRegular,
                    'air_sc' => $oldAirSc,
                    'rt_reg_non_vat' => $oldRtRegNonVat,
                    'rt_sc_non_vat' => $oldRtScNonVat,
                    'avi_regular' => $oldAofRegular,
                    'avi_sc' => $oldAofSc,
                    'aof_reg_non_vat' => $oldAofRegNonVat,
                    'aof_sc_non_vat' => $oldAofScNonVat,
                ],
                'arr_port' => $flightLegs['arr_port'],
                'dep_port' => $flightLegs['dep_port'],
                'has_arr_port' => $flightLegs['has_arr_port'],
                'has_dep_port' => $flightLegs['has_dep_port'],
                'leg1_code' => $airCalc['leg1_code'] ?? $leg1Code,
                'leg2_code' => $airCalc['leg2_code'] ?? $leg2Code,
                'route_summary' => $airCalc['route_summary'] ?? $routeSummary,
                'leg1_base' => $airCalc['leg1_base'] ?? ($flightLegs['arr_is_clark'] ? 7589 : 8482),
                'leg2_base' => $airCalc['leg2_base'] ?? ($flightLegs['dep_is_clark'] ? 7589 : 8482),
                'leg1_day_type' => $airCalc['leg1_day_type'] ?? 'WE',
                'leg2_day_type' => $airCalc['leg2_day_type'] ?? 'WE',
                'leg1_disc_percent' => $airCalc['leg1_disc_percent'] ?? 0,
                'leg2_disc_percent' => $airCalc['leg2_disc_percent'] ?? 0,
                'sc_disc_percent' => $airCalc['sc_disc_percent'] ?? 20,
                'leg1_reg' => $leg1Reg,
                'leg2_reg' => $leg2Reg,
                'leg1_sc' => $leg1Sc,
                'leg2_sc' => $leg2Sc,
                'leg1_reg_vat' => $leg1RegVat,
                'leg2_reg_vat' => $leg2RegVat,
                'leg1_sc_vat' => $leg1ScVat,
                'leg2_sc_vat' => $leg2ScVat,
                'leg1_active' => $isScActive ? $leg1Sc : $leg1Reg,
                'leg2_active' => $isScActive ? $leg2Sc : $leg2Reg,
                'leg1_active_vat' => $isScActive ? $leg1ScVat : $leg1RegVat,
                'leg2_active_vat' => $isScActive ? $leg2ScVat : $leg2RegVat,
                'is_senior_pwd' => $isScActive,
                'rt_fare_non_vat' => $activeRtNonVat,
                'aof_non_vat' => $activeAofNonVat,
                'non_vat_total' => $activeNonVatTotal,
                'vat' => $activeVat,
                'fare_with_vat' => round($airfare + $aof, 2),
                'rt_fare_reg_non_vat' => $rtFareRegNonVat,
                'rt_fare_sc_non_vat' => $rtFareScNonVat,
                'aof_reg_non_vat' => $aofRegNonVat,
                'aof_sc_non_vat' => $aofScNonVat,
            ],
        ];
    }

    public function isVillaUnit(string $roomType, string $rateMetadata = '', string $rateCode = '', array $rateValues = []): bool
    {
        $roomTypeUpper = strtoupper($roomType);
        $metaUpper = strtoupper($rateMetadata);
        $codeUpper = strtoupper(trim($rateCode));
        $combined = $metaUpper . '|' . $codeUpper . '|' . $roomTypeUpper;

        // List API product rate (KEY-SUITE / KEY-VILLA) overrides per-passenger FVN markers.
        if (str_contains($combined, 'KEY-SUITE')) {
            return false;
        }
        if (str_contains($combined, 'KEY-VILLA')) {
            return true;
        }

        if ($this->matchesSuiteProduct($combined, $metaUpper, $codeUpper, $rateValues)) {
            return false;
        }

        if ($this->matchesVillaProduct($combined, $metaUpper, $codeUpper, $rateValues)) {
            return true;
        }

        if (
            str_contains($roomTypeUpper, 'RGNCY') ||
            str_contains($roomTypeUpper, 'RGNY') ||
            str_contains($roomTypeUpper, 'REGENCY') ||
            str_contains($roomTypeUpper, 'ROYL') ||
            str_contains($roomTypeUpper, 'ROYAL') ||
            str_contains($roomTypeUpper, 'PV8') ||
            str_contains($roomTypeUpper, 'PRIVATE 8') ||
            str_contains($roomTypeUpper, 'PRIVATE8') ||
            str_contains($roomTypeUpper, 'SUITE') ||
            str_contains($metaUpper, 'SUITE') ||
            str_contains($metaUpper, 'ROYAL') ||
            str_contains($metaUpper, 'ROYL') ||
            str_contains($metaUpper, 'REGENCY') ||
            str_contains($metaUpper, 'RGNCY') ||
            str_contains($metaUpper, 'RGNY')
        ) {
            return false;
        }

        return true;
    }

    private function matchesSuiteProduct(string $combined, string $metaUpper, string $codeUpper, array $rateValues): bool
    {
        foreach (['KEY-SUITE', 'MSUITE-', 'GSUITE-'] as $needle) {
            if (str_contains($combined, $needle)) {
                return true;
            }
        }

        if ($codeUpper === '.02' || preg_match('/(?:^|\|)\.02(?:\||$)/', $metaUpper)) {
            return true;
        }

        if (str_contains($metaUpper, ' PKG')) {
            return true;
        }

        foreach ($rateValues as $v) {
            if (abs((float) $v - 0.02) < 0.0001) {
                return true;
            }
        }

        return false;
    }

    private function matchesVillaProduct(string $combined, string $metaUpper, string $codeUpper, array $rateValues): bool
    {
        foreach (['KEY-VILLA', 'MVILLA-', 'GVILLA-'] as $needle) {
            if (str_contains($combined, $needle)) {
                return true;
            }
        }

        if ($codeUpper === '.01' || preg_match('/(?:^|\|)\.01(?:\||$)/', $metaUpper)) {
            return true;
        }

        foreach ($rateValues as $v) {
            if (abs((float) $v - 0.01) < 0.0001) {
                return true;
            }
        }

        return false;
    }

    public function unitTypeLabel(string $roomType, string $rateMetadata = '', string $rateCode = '', array $rateValues = []): string
    {
        return $this->isVillaUnit($roomType, $rateMetadata, $rateCode, $rateValues) ? 'VILLA' : 'SUITE';
    }

    public function isExtraOccupant(int $occupantIndex, string $roomType = '', string $rateMetadata = '', string $rateCode = '', array $rateValues = []): bool
    {
        $isVilla = $this->isVillaUnit($roomType, $rateMetadata, $rateCode, $rateValues);
        $basePax = $isVilla ? 4 : 8;
        return $occupantIndex >= $basePax;
    }

    /**
     * Extra occupant gross rate: any API accommodation value → flat 3700 or custom settings (not FVN).
     * Villa 5th+ / suite 9th+ must never use 0.01 / 0.02 FVN markers from the API.
     */
    private function resolveExtraPersonGross(float $apiVal, bool $isVilla): float
    {
        $extraSet = $this->settings['extra_occupants'][$isVilla ? 'villa' : 'suite'] ?? [];
        $shouldOverride = $extraSet['override'] ?? true;
        $overrideAmt = (float)($extraSet['amount'] ?? self::EXTRA_PERSON_CHARGE);

        if ($shouldOverride || $apiVal <= 1.0) {
            return $overrideAmt;
        }
        return $apiVal > 0 ? $apiVal : $overrideAmt;
    }

    private function getAccommodationUnitRate($date, $isVilla, $isMember)
    {
        $dayOfWeek = date('w', strtotime($date));
        $isWeekend = ($dayOfWeek == 5 || $dayOfWeek == 6);

        // Try to fetch from Database first
        try {
            $prefix = $isMember ? 'M' : 'G';
            $type = $isVilla ? 'VILLA' : 'SUITE';
            $suffix = $isWeekend ? 'WKENDS' : 'WKDAYS';
            $code = "{$prefix}{$type}-{$suffix}";

            $rate = \App\Models\Rate::where('rate_code', $code)->first();
            if ($rate) {
                return (float) $rate->rate_value;
            }
        } catch (\Exception $e) {
            // Fallback to hardcoded if table doesn't exist yet
        }

        if ($isMember) {
            if ($isVilla)
                return $isWeekend ? 14000 : 10000;
            return $isWeekend ? 21000 : 15000;
        } else {
            if ($isVilla)
                return $isWeekend ? 29500 : 22500;
            return $isWeekend ? 45500 : 32500;
        }
    }

    private function getExtraPersonRate($date, $isMember)
    {
        try {
            $rate = \App\Models\Rate::where('rate_code', $isMember ? 'MVILLA-WKDAYS' : 'GVILLA-WKDAYS')->first();
            if ($rate) {
                $extraVal = (float)$rate->rate_extra;
                return ($extraVal > 100) ? $extraVal : self::EXTRA_PERSON_CHARGE;
            }
        } catch (\Exception $e) {
        }

        return self::EXTRA_PERSON_CHARGE;
    }

    /**
     * Determine if the Old Rate / Old AOF option is available for a reservation date.
     * Available when check-in date is on/before the Stated End Date (e.g. 2026-12-31)
     * OR falls inside a Peak Period that starts on/before the Stated End Date (e.g. Dec 23, 2026 - Jan 3, 2027 Yuletide).
     * 2027 Peak Periods (and 2027 dates after Dec 2026 Yuletide) strictly use New Rates.
     */
    public function isLegacyOptionAvailable(?string $checkInDate = null): bool
    {
        $legacy = $this->settings['legacy_setup'] ?? [];
        if (isset($legacy['enabled']) && empty($legacy['enabled'])) {
            return false;
        }
        $endDate = trim((string) ($legacy['end_date'] ?? '2026-12-31'));
        if ($endDate === '') {
            return true;
        }
        $endTs = strtotime(substr($endDate, 0, 10) . ' 23:59:59');
        if ($endTs === false) {
            return true;
        }
        if ($checkInDate) {
            $checkInTs = strtotime(substr(trim($checkInDate), 0, 10));
            if ($checkInTs !== false) {
                if ($checkInTs <= $endTs) {
                    return true;
                }
                // Also allow if checkInDate falls within a Peak Period that starts on or before the cutoff date (e.g. Dec 23, 2026 – Jan 3, 2027 Yuletide)
                $peakPeriods = $this->settings['promo_rates']['peak_periods'] ?? [];
                foreach ($peakPeriods as $period) {
                    $pStart = !empty($period['start']) ? strtotime($period['start']) : null;
                    $pEnd   = !empty($period['end']) ? strtotime($period['end'] . ' 23:59:59') : null;
                    if ($pStart && $pEnd && $pStart <= $endTs && $checkInTs >= $pStart && $checkInTs <= $pEnd) {
                        return true;
                    }
                }
                return false;
            }
        }
        return time() <= $endTs;
    }

    /**
     * Calculate AOF using the old single-amount setup for reservations on or before the Legacy End Date.
     */
    private function calculateLegacyAof(?string $date): float
    {
        $legacy = $this->settings['legacy_setup'] ?? [];
        $fallbackAof = (float) ($legacy['aof_amount'] ?? 2000);

        $aofSettings = $this->settings['fees']['aof'] ?? [];
        $activePeriods = $aofSettings['active_periods'] ?? [];
        if ($date && !empty($activePeriods)) {
            $currentDate = strtotime($date);
            foreach ($activePeriods as $period) {
                $start = !empty($period['start']) ? strtotime($period['start']) : null;
                $end = !empty($period['end']) ? strtotime($period['end']) : null;
                if ($start && $end && $currentDate >= $start && $currentDate <= $end) {
                    if (isset($period['amount']) && !isset($period['guest_amount'])) {
                        return (float) $period['amount'];
                    }
                    return $fallbackAof;
                }
            }
        }

        return $fallbackAof;
    }

    /**
     * Resolve outbound (arrPort -> Balesin) and return (Balesin -> depPort) flight legs.
     * Supports "Manila" and "Clark" from API fields "arrPort" and "depPort".
     * If one port is empty, it defaults to the other port; if both are empty, falls back to metadata/remarks or Manila.
     */
    private function resolveFlightLegs(array $passenger): array
    {
        $arrPortRaw = strtolower(trim((string) ($passenger['arrPort'] ?? $passenger['arrport'] ?? '')));
        $depPortRaw = strtolower(trim((string) ($passenger['depPort'] ?? $passenger['depport'] ?? '')));

        $parsePort = function (string $portStr): ?string {
            if ($portStr === '') {
                return null;
            }
            if (str_contains($portStr, 'clark') || str_contains($portStr, 'crk')) {
                return 'clark';
            }
            if (str_contains($portStr, 'manila') || str_contains($portStr, 'mnl')) {
                return 'manila';
            }
            return null;
        };

        $arrPort = $parsePort($arrPortRaw);
        $depPort = $parsePort($depPortRaw);
        $hasArrPort = ($arrPort !== null);
        $hasDepPort = ($depPort !== null);

        if ($arrPort === null && $depPort === null) {
            $metaStr = strtolower(($passenger['rate_metadata'] ?? '') . ' ' . ($passenger['remarks'] ?? '') . ' ' . ($passenger['route'] ?? ''));
            $fallback = (str_contains($metaStr, 'clark') || str_contains($metaStr, 'crk')) ? 'clark' : 'manila';
            $arrPort = $fallback;
            $depPort = $fallback;
        } elseif ($arrPort === null) {
            $arrPort = $depPort;
        } elseif ($depPort === null) {
            $depPort = $arrPort;
        }

        $arrIsClark = ($arrPort === 'clark');
        $depIsClark = ($depPort === 'clark');

        return [
            'arr_port'      => $arrIsClark ? 'Clark' : 'Manila',
            'dep_port'      => $depIsClark ? 'Clark' : 'Manila',
            'has_arr_port'  => $hasArrPort,
            'has_dep_port'  => $hasDepPort,
            'arr_is_clark'  => $arrIsClark,
            'dep_is_clark'  => $depIsClark,
            'is_clark_only' => ($arrIsClark && $depIsClark),
            'outbound_key'  => $arrIsClark ? 'clark - balesin' : 'manila - balesin',
            'return_key'    => $depIsClark ? 'balesin - clark' : 'balesin - manila',
        ];
    }

    private function calculateSectoralAirfareBreakdown(array $passenger, string $passengerClass, ?string $checkInDate, bool $isPeak = false, ?array $matchedPeakPeriod = null): array
    {
        $flightLegs = $this->resolveFlightLegs($passenger);
        $hasArrPort = $flightLegs['has_arr_port'];
        $hasDepPort = $flightLegs['has_dep_port'];
        $leg1Code = $flightLegs['arr_is_clark'] ? 'CRK - BSI' : 'MNL - BSI';
        $leg2Code = $flightLegs['dep_is_clark'] ? 'BSI - CRK' : 'BSI - MNL';
        $routeSummary = $leg1Code . ' / ' . $leg2Code;

        if (!$hasArrPort && !$hasDepPort) {
            return [
                'rt_fare_reg_non_vat' => 0.0,
                'rt_fare_sc_non_vat'  => 0.0,
                'air_regular'         => 0.0,
                'air_sc'              => 0.0,
                'leg1_code'           => $leg1Code,
                'leg2_code'           => $leg2Code,
                'route_summary'       => '',
                'leg1_base'           => 0.0,
                'leg2_base'           => 0.0,
                'leg1_day_type'       => '',
                'leg2_day_type'       => '',
                'leg1_disc_percent'   => 0.0,
                'leg2_disc_percent'   => 0.0,
                'sc_disc_percent'     => 0.0,
                'leg1_reg'            => 0.0,
                'leg2_reg'            => 0.0,
                'leg1_sc'             => 0.0,
                'leg2_sc'             => 0.0,
                'leg1_reg_vat'        => 0.0,
                'leg2_reg_vat'        => 0.0,
                'leg1_sc_vat'         => 0.0,
                'leg2_sc_vat'         => 0.0,
            ];
        }

        $baseRates = $this->settings['base_rates'] ?? [];
        if ($passengerClass === 'employee') {
            $empRate = (float) ($baseRates['employee'] ?? 2800);
            $halfEmp = round($empRate / 2, 0);
            $leg1Emp = $hasArrPort ? $halfEmp : 0.0;
            $leg2Emp = $hasDepPort ? ($empRate - $halfEmp) : 0.0;
            $totEmp  = $leg1Emp + $leg2Emp;
            return [
                'rt_fare_reg_non_vat' => $totEmp,
                'rt_fare_sc_non_vat'  => $totEmp,
                'air_regular'         => $totEmp,
                'air_sc'              => $totEmp,
                'leg1_code'           => $leg1Code,
                'leg2_code'           => $leg2Code,
                'route_summary'       => $routeSummary,
                'leg1_base'           => $leg1Emp,
                'leg2_base'           => $leg2Emp,
                'leg1_day_type'       => 'Employee',
                'leg2_day_type'       => 'Employee',
                'leg1_disc_percent'   => 0.0,
                'leg2_disc_percent'   => 0.0,
                'sc_disc_percent'     => 0.0,
                'leg1_reg'            => $leg1Emp,
                'leg2_reg'            => $leg2Emp,
                'leg1_sc'             => $leg1Emp,
                'leg2_sc'             => $leg2Emp,
                'leg1_reg_vat'        => $leg1Emp,
                'leg2_reg_vat'        => $leg2Emp,
                'leg1_sc_vat'         => $leg1Emp,
                'leg2_sc_vat'         => $leg2Emp,
            ];
        }

        $effectiveClass = ($passengerClass === 'others') ? 'member' : $passengerClass;
        $weekdayExtraEnabled = (bool) ($baseRates['weekday_extra_discount_enabled'] ?? true);
        $weekdayExtraFallback = (float) ($baseRates['weekday_extra_discount_percent'] ?? 10);
        $weekdayExtraMemberPercent = (float) ($baseRates['weekday_extra_member_discount_percent'] ?? $weekdayExtraFallback);
        $weekdayExtraGuestPercent = (float) ($baseRates['weekday_extra_guest_discount_percent'] ?? $weekdayExtraFallback);
        $guestDiscPercent = (float) ($baseRates['guest_discount_percent'] ?? 20);
        $memberDiscPercent = (float) ($baseRates['member_discount_percent'] ?? 40);

        $vatRate = (float) ($this->settings['discounts']['vat_rate'] ?? 12);
        $scSettings = $this->settings['discounts']['sc_pwd'] ?? [];
        $removeVat = $scSettings['remove_vat'] ?? true;
        $applyDisc = $scSettings['apply_discount'] ?? true;
        $scDiscPercent = $applyDisc ? (float) ($scSettings['additional_discount_percent'] ?? 20) : 0.0;

        $sectoralRates = $this->settings['sectoral_rates'] ?? [];
        $sectorMap = [];
        foreach ($sectoralRates as $sr) {
            $dest = strtolower(trim($sr['destination'] ?? ''));
            if ($dest !== '') {
                $sectorMap[$dest] = $sr;
            }
        }

        // Identify flight legs from arrPort and depPort (Manila or Clark), falling back to metadata/remarks
        $outboundKey = $flightLegs['outbound_key'];
        $returnKey = $flightLegs['return_key'];

        $checkOutDate = $passenger['depdt'] ?? $passenger['depDt'] ?? $checkInDate;

        $outboundLeg = $sectorMap[$outboundKey] ?? ($sectorMap['manila - balesin'] ?? null);
        $returnLeg = $sectorMap[$returnKey] ?? ($sectorMap['balesin - manila'] ?? $outboundLeg);

        $base1Raw = (float) ($outboundLeg['airfare_base_rate'] ?? ($flightLegs['arr_is_clark'] ? 7589 : 8482));
        $base2Raw = (float) ($returnLeg['airfare_base_rate'] ?? ($flightLegs['dep_is_clark'] ? 7589 : 8482));

        $resolveExactBase = function (float $val, bool $isReturnLeg): float {
            if (abs($val - 8482) < 1) {
                return 8482.14;
            }
            if (abs($val - 7589) < 1) {
                return $isReturnLeg ? 7589.29 : 7589.28;
            }
            return $val;
        };

        $base1 = $resolveExactBase($base1Raw, false);
        $base2 = $resolveExactBase($base2Raw, true);

        $peakPeriods = $this->settings['promo_rates']['peak_periods'] ?? [];
        $isDateInPeak = function (?string $dateStr) use ($peakPeriods): bool {
            if (!$dateStr) {
                return false;
            }
            $ts = strtotime(substr(trim($dateStr), 0, 10));
            if ($ts === false) {
                return false;
            }
            foreach ($peakPeriods as $period) {
                $pStart = !empty($period['start']) ? strtotime($period['start']) : null;
                $pEnd   = !empty($period['end']) ? strtotime($period['end'] . ' 23:59:59') : null;
                if ($pStart && $pEnd && $ts >= $pStart && $ts <= $pEnd) {
                    return true;
                }
            }
            return false;
        };

        $resolveLegMeta = function (?string $dateStr) use ($effectiveClass, $guestDiscPercent, $memberDiscPercent, $weekdayExtraEnabled, $weekdayExtraMemberPercent, $weekdayExtraGuestPercent, $isPeak, $isDateInPeak): array {
            $legPeak = $isPeak || $isDateInPeak($dateStr);
            $isWeekday = false;
            if ($dateStr && !$legPeak) {
                $ts = strtotime($dateStr);
                if ($ts !== false) {
                    $dayNum = (int) date('N', $ts); // 1=Mon, 2=Tue, 3=Wed, 4=Thu, 5=Fri, 6=Sat, 7=Sun
                    // Weekday is Mon to Thu (1, 2, 3, 4); Weekend is Fri to Sun (5, 6, 7)
                    $isWeekday = in_array($dayNum, [1, 2, 3, 4], true);
                }
            }

            $disc = ($effectiveClass === 'member') ? $memberDiscPercent : (($effectiveClass === 'public') ? 0.0 : $guestDiscPercent);
            if (!$legPeak && $weekdayExtraEnabled && $isWeekday && $effectiveClass !== 'public') {
                $disc += ($effectiveClass === 'member') ? $weekdayExtraMemberPercent : $weekdayExtraGuestPercent;
            }
            return [
                'day_type'     => $legPeak ? 'PEAK' : ($isWeekday ? 'WD' : 'WE'),
                'disc_percent' => $disc,
            ];
        };

        $leg1Meta = $resolveLegMeta($checkInDate);
        $leg2Meta = $resolveLegMeta($checkOutDate);

        // Step 1 & 2 (Regular — only calculate populated legs, rounded to whole numbers)
        $leg1Reg = $hasArrPort ? ($base1 * (1 - ($leg1Meta['disc_percent'] / 100))) : 0.0;
        $leg2Reg = $hasDepPort ? ($base2 * (1 - ($leg2Meta['disc_percent'] / 100))) : 0.0;

        // If a custom Member/Guest Peak Period rate was configured on the matched Peak Period, apply it
        if ($isPeak && $matchedPeakPeriod && in_array($effectiveClass, ['member', 'guest'], true)) {
            $cfgPeakRate = (float) ($matchedPeakPeriod[$effectiveClass . '_rate'] ?? 0);
            $defaultPeakMnl = ($effectiveClass === 'member') ? 11400.0 : 15200.0;
            if ($cfgPeakRate > 0 && abs($cfgPeakRate - $defaultPeakMnl) >= 1.0) {
                $customNonVatRt = $cfgPeakRate / (1 + ($vatRate / 100));
                $leg1Reg = $hasArrPort ? ($customNonVatRt / 2) : 0.0;
                $leg2Reg = $hasDepPort ? ($customNonVatRt / 2) : 0.0;
            }
        }

        $rtFareRegRaw = $leg1Reg + $leg2Reg;
        $rtFareRegNonVat = round($rtFareRegRaw, 0);
        $airRegular = round($rtFareRegRaw * (1 + ($vatRate / 100)), 0);

        // Step 1 & 2 (Senior / PWD: 20% off standard sectoral base fare, VAT exempt — only populated legs)
        $leg1Sc = $hasArrPort ? ($base1 * (1 - ($scDiscPercent / 100))) : 0.0;
        $leg2Sc = $hasDepPort ? ($base2 * (1 - ($scDiscPercent / 100))) : 0.0;
        $rtFareScRaw = $leg1Sc + $leg2Sc;
        $rtFareScNonVat = round($rtFareScRaw, 0);
        $airSc = $removeVat ? $rtFareScNonVat : round($rtFareScRaw * (1 + ($vatRate / 100)), 0);

        return [
            'rt_fare_reg_non_vat' => $rtFareRegNonVat,
            'rt_fare_sc_non_vat'  => $rtFareScNonVat,
            'air_regular'         => $airRegular,
            'air_sc'              => $airSc,
            'leg1_code'           => $leg1Code,
            'leg2_code'           => $leg2Code,
            'route_summary'       => $routeSummary,
            'leg1_base'           => $hasArrPort ? round($base1, 0) : 0.0,
            'leg2_base'           => $hasDepPort ? round($base2, 0) : 0.0,
            'leg1_day_type'       => $leg1Meta['day_type'],
            'leg2_day_type'       => $leg2Meta['day_type'],
            'leg1_disc_percent'   => $leg1Meta['disc_percent'],
            'leg2_disc_percent'   => $leg2Meta['disc_percent'],
            'sc_disc_percent'     => $scDiscPercent,
            'leg1_reg'            => round($leg1Reg, 0),
            'leg2_reg'            => round($leg2Reg, 0),
            'leg1_sc'             => round($leg1Sc, 0),
            'leg2_sc'             => round($leg2Sc, 0),
            'leg1_reg_vat'        => $hasArrPort ? round($leg1Reg * (1 + ($vatRate / 100)), 0) : 0.0,
            'leg2_reg_vat'        => $hasDepPort ? round($leg2Reg * (1 + ($vatRate / 100)), 0) : 0.0,
            'leg1_sc_vat'         => $hasArrPort ? ($removeVat ? round($leg1Sc, 0) : round($leg1Sc * (1 + ($vatRate / 100)), 0)) : 0.0,
            'leg2_sc_vat'         => $hasDepPort ? ($removeVat ? round($leg2Sc, 0) : round($leg2Sc * (1 + ($vatRate / 100)), 0)) : 0.0,
        ];
    }

    private function calculateAofBreakdown(?string $date, string $paxClass = 'guest', bool $isClark = false): array
    {
        $aofSettings = $this->settings['fees']['aof'] ?? [];
        $activePeriods = $aofSettings['active_periods'] ?? [];

        if (!$date || empty($activePeriods)) {
            return [
                'aof_reg_non_vat' => 0.0,
                'aof_sc_non_vat'  => 0.0,
                'avi_regular'     => 0.0,
                'avi_sc'          => 0.0,
            ];
        }

        $vatRate = (float) ($this->settings['discounts']['vat_rate'] ?? 12);
        $scSettings = $this->settings['discounts']['sc_pwd'] ?? [];
        $removeVat = $scSettings['remove_vat'] ?? true;
        $applyDisc = $scSettings['apply_discount'] ?? true;
        $scDiscPercent = $applyDisc ? (float) ($scSettings['additional_discount_percent'] ?? 20) : 0.0;

        $currentDate = strtotime($date);
        foreach ($activePeriods as $period) {
            $start = !empty($period['start']) ? strtotime($period['start']) : null;
            $end = !empty($period['end']) ? strtotime($period['end']) : null;
            if ($start && $end && $currentDate >= $start && $currentDate <= $end) {
                $hasTieredAof = isset($period['guest_amount']) || isset($period['member_amount']);
                if ($hasTieredAof) {
                    $guestAmt = round((float) ($period['guest_amount'] ?? ($period['amount'] ?? 2500)), 0);
                    $memberAmt = round((float) ($period['member_amount'] ?? 2200), 0);

                    $configuredAmt = ($paxClass === 'member') ? $memberAmt : $guestAmt;
                    $aviRegular = $configuredAmt;
                    $aofRegNonVat = round($configuredAmt / (1 + ($vatRate / 100)), 0);

                    // Senior/PWD AOF: VAT Exempt & 20% off Non-VAT base
                    $scTargetAmt = $isClark ? $guestAmt : $configuredAmt;
                    $scBaseNonVat = $removeVat ? ($scTargetAmt / (1 + ($vatRate / 100))) : $scTargetAmt;
                    $aofScNonVat = round($scBaseNonVat * (1 - ($scDiscPercent / 100)), 0);
                    $aviSc = $aofScNonVat;

                    return [
                        'aof_reg_non_vat' => $aofRegNonVat,
                        'aof_sc_non_vat'  => $aofScNonVat,
                        'avi_regular'     => $aviRegular,
                        'avi_sc'          => $aviSc,
                    ];
                }

                // Completed/past period with fixed single amount
                $amount = round((float) ($period['amount'] ?? 0), 0);
                return [
                    'aof_reg_non_vat' => round($amount / (1 + ($vatRate / 100)), 0),
                    'aof_sc_non_vat'  => $amount,
                    'avi_regular'     => $amount,
                    'avi_sc'          => $amount,
                ];
            }
        }

        return [
            'aof_reg_non_vat' => 0.0,
            'aof_sc_non_vat'  => 0.0,
            'avi_regular'     => 0.0,
            'avi_sc'          => 0.0,
        ];
    }
}
