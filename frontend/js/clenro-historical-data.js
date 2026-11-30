c/**
 * CLENRO Historical Data — Authoritative Cagayan de Oro Dataset & 0.58 kg/capita/day Calibration Engine
 *
 * Scope:
 * - All 80 Cagayan de Oro City Barangays (2020 PSA Census: 728,402 total population)
 * - Recalibrated Solid Waste Generation per Capita: 0.58 kg/person/day (exact; replaces 0.42 & floating-point drift)
 * - Exact Citywide Generation: 422,473.16 kg/day (422.47 metric tons/day · 154,202.70 metric tons/year)
 * - Audited & Balanced Solid Waste Classification (100.0% exact):
 *     Residual 14% · Biodegradable 38% · Recyclable 43% · Special Waste 5%
 *     (Fixes prior spreadsheet errors: Row 2-80 17% residual bug, Row 80 35% recyclable typo, 107%-110% sum overflow)
 * - Special Commercial Market Corridors: Cogon Market Zone & Carmen Market Zone
 * - Audited Consolidated Landfill (2025-2026), CMRF Dagong Zayas, and BESWM-SCMAR Diversion datasets
 */
    (function (global) {
        'use strict';

        const PER_CAPITA_KG_DAY = 0.58;
        const TRUCK_TARGET_TONS = 4.00;
        const M3_PER_TON = 2.50;

        // Audited Waste Characterization Ratios (exact 100.0% sum)
        const WASTE_COMPOSITION = {
            residual: { key: 'residual', label: 'Residual', pct: 14, ratio: 0.14, color: '#14532d' },
            biodegradable: { key: 'biodegradable', label: 'Biodegradable', pct: 38, ratio: 0.38, color: '#16a34a' },
            recyclable: { key: 'recyclable', label: 'Recyclable', pct: 43, ratio: 0.43, color: '#4ade80' },
            special: { key: 'special', label: 'Special Waste', pct: 5, ratio: 0.05, color: '#d97706' }
        };

        // Complete 80 Cagayan de Oro Barangays (2020 Census — Exact Total: 728,402)
        const RAW_CDO_80_BARANGAYS = [
            // District 1 — Urban / Westbound / Suburban (11)
            { name: 'Carmen', pop: 77756, sector: 'District 1' },
            { name: 'Balulang', pop: 42205, sector: 'District 1' },
            { name: 'Kauswagan', pop: 40239, sector: 'District 1' },
            { name: 'Bulua', pop: 35397, sector: 'District 1' },
            { name: 'Canitoan', pop: 34250, sector: 'District 1' },
            { name: 'Lumbia', pop: 31504, sector: 'District 1' },
            { name: 'Iponan', pop: 27521, sector: 'District 1' },
            { name: 'Patag', pop: 17941, sector: 'District 1' },
            { name: 'Bayabas', pop: 13991, sector: 'District 1' },
            { name: 'Pagatpat', pop: 13007, sector: 'District 1' },
            { name: 'Bonbon', pop: 10976, sector: 'District 1' },

            // District 2 — Eastbound / Highway / River & Coastal (15)
            { name: 'Lapasan', pop: 39234, sector: 'District 2' },
            { name: 'Camaman-an', pop: 35238, sector: 'District 2' },
            { name: 'Bugo', pop: 31229, sector: 'District 2' },
            { name: 'Gusa', pop: 28974, sector: 'District 2' },
            { name: 'Tablon', pop: 24578, sector: 'District 2' },
            { name: 'Cugman', pop: 23468, sector: 'District 2' },
            { name: 'Macasandig', pop: 23235, sector: 'District 2' },
            { name: 'Macabalan', pop: 19562, sector: 'District 2' },
            { name: 'Agusan', pop: 19039, sector: 'District 2' },
            { name: 'Puntod', pop: 18775, sector: 'District 2' },
            { name: 'Indahag', pop: 17831, sector: 'District 2' },
            { name: 'Puerto', pop: 13174, sector: 'District 2' },
            { name: 'Consolacion', pop: 9396, sector: 'District 2' },
            { name: 'Balubal', pop: 7013, sector: 'District 2' },
            { name: 'Nazareth', pop: 6971, sector: 'District 2' },

            // Urban Core Poblacion Barangays 1–40 (40)
            { name: 'Barangay 1', pop: 168, sector: 'Poblacion 1–40' },
            { name: 'Barangay 2', pop: 50, sector: 'Poblacion 1–40' },
            { name: 'Barangay 3', pop: 93, sector: 'Poblacion 1–40' },
            { name: 'Barangay 4', pop: 68, sector: 'Poblacion 1–40' },
            { name: 'Barangay 5', pop: 34, sector: 'Poblacion 1–40' },
            { name: 'Barangay 6', pop: 33, sector: 'Poblacion 1–40' },
            { name: 'Barangay 7', pop: 544, sector: 'Poblacion 1–40' },
            { name: 'Barangay 8', pop: 90, sector: 'Poblacion 1–40' },
            { name: 'Barangay 9', pop: 130, sector: 'Poblacion 1–40' },
            { name: 'Barangay 10', pop: 557, sector: 'Poblacion 1–40' },
            { name: 'Barangay 11', pop: 162, sector: 'Poblacion 1–40' },
            { name: 'Barangay 12', pop: 257, sector: 'Poblacion 1–40' },
            { name: 'Barangay 13', pop: 965, sector: 'Poblacion 1–40' },
            { name: 'Barangay 14', pop: 351, sector: 'Poblacion 1–40' },
            { name: 'Barangay 15', pop: 1847, sector: 'Poblacion 1–40' },
            { name: 'Barangay 16', pop: 25, sector: 'Poblacion 1–40' },
            { name: 'Barangay 17', pop: 2058, sector: 'Poblacion 1–40' },
            { name: 'Barangay 18', pop: 1269, sector: 'Poblacion 1–40' },
            { name: 'Barangay 19', pop: 227, sector: 'Poblacion 1–40' },
            { name: 'Barangay 20', pop: 80, sector: 'Poblacion 1–40' },
            { name: 'Barangay 21', pop: 363, sector: 'Poblacion 1–40' },
            { name: 'Barangay 22', pop: 3324, sector: 'Poblacion 1–40' },
            { name: 'Barangay 23', pop: 936, sector: 'Poblacion 1–40' },
            { name: 'Barangay 24', pop: 607, sector: 'Poblacion 1–40' },
            { name: 'Barangay 25', pop: 661, sector: 'Poblacion 1–40' },
            { name: 'Barangay 26', pop: 1215, sector: 'Poblacion 1–40' },
            { name: 'Barangay 27', pop: 1601, sector: 'Poblacion 1–40' },
            { name: 'Barangay 28', pop: 493, sector: 'Poblacion 1–40' },
            { name: 'Barangay 29', pop: 476, sector: 'Poblacion 1–40' },
            { name: 'Barangay 30', pop: 678, sector: 'Poblacion 1–40' },
            { name: 'Barangay 31', pop: 575, sector: 'Poblacion 1–40' },
            { name: 'Barangay 32', pop: 792, sector: 'Poblacion 1–40' },
            { name: 'Barangay 33', pop: 84, sector: 'Poblacion 1–40' },
            { name: 'Barangay 34', pop: 529, sector: 'Poblacion 1–40' },
            { name: 'Barangay 35', pop: 2002, sector: 'Poblacion 1–40' },
            { name: 'Barangay 36', pop: 447, sector: 'Poblacion 1–40' },
            { name: 'Barangay 37', pop: 181, sector: 'Poblacion 1–40' },
            { name: 'Barangay 38', pop: 48, sector: 'Poblacion 1–40' },
            { name: 'Barangay 39', pop: 17, sector: 'Poblacion 1–40' },
            { name: 'Barangay 40', pop: 339, sector: 'Poblacion 1–40' },

            // Hinterland & Upland Barangays (14)
            { name: 'Dansolihon', pop: 6206, sector: 'Hinterland / Upland' },
            { name: 'Mambuaya', pop: 5963, sector: 'Hinterland / Upland' },
            { name: 'Tignapoloan', pop: 5621, sector: 'Hinterland / Upland' },
            { name: 'Bayanga', pop: 3402, sector: 'Hinterland / Upland' },
            { name: 'Baikingon', pop: 2879, sector: 'Hinterland / Upland' },
            { name: 'Tagpangi', pop: 2823, sector: 'Hinterland / Upland' },
            { name: 'Pagalungan', pop: 2410, sector: 'Hinterland / Upland' },
            { name: 'F.S Catanico', pop: 2364, sector: 'Hinterland / Upland' },
            { name: 'Tumpagon', pop: 2305, sector: 'Hinterland / Upland' },
            { name: 'Besigan', pop: 1700, sector: 'Hinterland / Upland' },
            { name: 'San Simon', pop: 1642, sector: 'Hinterland / Upland' },
            { name: 'Pigsag-an', pop: 1428, sector: 'Hinterland / Upland' },
            { name: 'Taglimao', pop: 1391, sector: 'Hinterland / Upland' },
            { name: 'Tuburan', pop: 1388, sector: 'Hinterland / Upland' }
        ];

        function round2(n) {
            return Math.round((Number(n) + Number.EPSILON) * 100) / 100;
        }

        function round3(n) {
            return Math.round((Number(n) + Number.EPSILON) * 1000) / 1000;
        }

        // Build exact recalibrated metrics for all 80 CDO barangays at 0.58 kg/capita/day
        const CDO_BARANGAY_PROFILES = RAW_CDO_80_BARANGAYS.map((b) => {
            const dailyKg = round2(b.pop * PER_CAPITA_KG_DAY);
            const dailyTons = round3(dailyKg / 1000);
            const monthlyTons = round2(dailyTons * 30);
            const annualTons = round2(dailyTons * 365);

            const residualKg = round2(dailyKg * WASTE_COMPOSITION.residual.ratio);
            const biodegradableKg = round2(dailyKg * WASTE_COMPOSITION.biodegradable.ratio);
            const recyclableKg = round2(dailyKg * WASTE_COMPOSITION.recyclable.ratio);
            // Compute specialKg as remainder so the 4 streams sum to dailyKg with 0.00 rounding drift
            const specialKg = round2(dailyKg - residualKg - biodegradableKg - recyclableKg);

            // Trips per month calibrated to sector collection frequency & daily tonnage
            let tripsPerMonth = 8;
            if (b.sector === 'Hinterland / Upland') {
                tripsPerMonth = dailyTons >= 2.5 ? 6 : (dailyTons >= 1.2 ? 4 : 2);
            } else if (b.sector === 'Poblacion 1–40') {
                tripsPerMonth = dailyTons >= 1.0 ? 12 : (dailyTons >= 0.4 ? 8 : 4);
            } else {
                // District 1 & District 2 major urban barangays: scale trips to realistic 3.5-5.5t payloads
                tripsPerMonth = Math.max(8, Math.round(monthlyTons / (dailyTons >= 20 ? 5.15 : (dailyTons >= 12 ? 4.35 : 3.55))));
            }

            return {
                name: b.name,
                population: b.pop,
                sector: b.sector,
                perCapitaKgDay: PER_CAPITA_KG_DAY,
                dailyKg,
                dailyTons,
                monthlyTons,
                annualTons,
                residualKg,
                biodegradableKg,
                recyclableKg,
                specialKg,
                tripsPerMonth
            };
        });

        const CDO_BARANGAY_BY_NAME = {};
        CDO_BARANGAY_PROFILES.forEach((p) => {
            CDO_BARANGAY_BY_NAME[p.name.toLowerCase()] = p;
        });

        // Special Commercial Market Zones (Commercial trading overlays monitored separately from residential census)
        const SPECIAL_MARKET_PROFILES = [
            {
                name: 'Cogon Market Zone',
                population: 0,
                sector: 'Market Zone',
                perCapitaKgDay: PER_CAPITA_KG_DAY,
                dailyKg: 19600.00,
                dailyTons: 19.60,
                monthlyTons: 588.00,
                annualTons: 7154.00,
                residualKg: 2744.00,
                biodegradableKg: 7448.00,
                recyclableKg: 8428.00,
                specialKg: 980.00,
                tripsPerMonth: 90,
                isCommercialOverlay: true
            },
            {
                name: 'Carmen Market Zone',
                population: 0,
                sector: 'Market Zone',
                perCapitaKgDay: PER_CAPITA_KG_DAY,
                dailyKg: 17100.00,
                dailyTons: 17.10,
                monthlyTons: 513.00,
                annualTons: 6241.50,
                residualKg: 2394.00,
                biodegradableKg: 6498.00,
                recyclableKg: 7353.00,
                specialKg: 855.00,
                tripsPerMonth: 86,
                isCommercialOverlay: true
            }
        ];

        const CENSUS_TOTALS = CDO_BARANGAY_PROFILES.reduce((acc, b) => {
            acc.barangayCount += 1;
            acc.population += b.population;
            acc.dailyKg += b.dailyKg;
            acc.residualKg += b.residualKg;
            acc.biodegradableKg += b.biodegradableKg;
            acc.recyclableKg += b.recyclableKg;
            acc.specialKg += b.specialKg;
            return acc;
        }, {
            barangayCount: 0,
            population: 0,
            dailyKg: 0,
            residualKg: 0,
            biodegradableKg: 0,
            recyclableKg: 0,
            specialKg: 0
        });

        CENSUS_TOTALS.dailyKg = round2(CENSUS_TOTALS.dailyKg);
        CENSUS_TOTALS.dailyTons = round2(CENSUS_TOTALS.dailyKg / 1000);
        CENSUS_TOTALS.monthlyTons = round2(CENSUS_TOTALS.dailyTons * 30);
        CENSUS_TOTALS.annualTons = round2(CENSUS_TOTALS.dailyTons * 365);
        CENSUS_TOTALS.residualKg = round2(CENSUS_TOTALS.residualKg);
        CENSUS_TOTALS.biodegradableKg = round2(CENSUS_TOTALS.biodegradableKg);
        CENSUS_TOTALS.recyclableKg = round2(CENSUS_TOTALS.recyclableKg);
        CENSUS_TOTALS.specialKg = round2(CENSUS_TOTALS.specialKg);

        // =========================================================================
        // Audited Official Consolidated Landfill, CMRF & SCMAR Records (2024–2026)
        // All summary totals computed dynamically from rows (0 arithmetic drift)
        // =========================================================================
        const LANDFILL_MONTHLY = [
            { month: 'January', monthNum: 1, kg2025: 12546800, kg2026: 13863218, days: 31 },
            { month: 'February', monthNum: 2, kg2025: 10717536, kg2026: 11281020, days: 28 },
            { month: 'March', monthNum: 3, kg2025: 11500100, kg2026: 11200000, days: 31 },
            { month: 'April', monthNum: 4, kg2025: 10901905, kg2026: 10699580, days: 30 },
            { month: 'May', monthNum: 5, kg2025: 11844767, kg2026: 12391970, days: 31 },
            { month: 'June', monthNum: 6, kg2025: 12474930, kg2026: 13305484, days: 30 },
            { month: 'July', monthNum: 7, kg2025: 11675920, kg2026: 14023977, days: 31 },
            { month: 'August', monthNum: 8, kg2025: 12138462, kg2026: 13092322, days: 31, isSurge: 'Higalaay Fiesta' },
            { month: 'September', monthNum: 9, kg2025: 10901905, kg2026: 13311795, days: 30 },
            { month: 'October', monthNum: 10, kg2025: 13175650, kg2026: 13690110, days: 31 },
            { month: 'November', monthNum: 11, kg2025: 11994020, kg2026: null, days: 30 },
            { month: 'December', monthNum: 12, kg2025: 14261585, kg2026: null, days: 31, isSurge: 'Holiday Rush' }
        ].map((m) => {
            const tons2025 = round2(m.kg2025 / 1000);
            const tons2026 = m.kg2026 !== null ? round2(m.kg2026 / 1000) : null;
            const yoyNum = tons2026 !== null ? round2(((tons2026 - tons2025) / tons2025) * 100) : null;
            return {
                ...m,
                tons2025,
                tons2026,
                yoyNum,
                yoyPct: yoyNum !== null ? `${yoyNum >= 0 ? '+' : ''}${yoyNum.toFixed(1)}%` : '—'
            };
        });

        const total2025Kg = LANDFILL_MONTHLY.reduce((s, m) => s + m.kg2025, 0);
        const total2026YtdKg = LANDFILL_MONTHLY.reduce((s, m) => s + (m.kg2026 || 0), 0);
        const days2026Ytd = LANDFILL_MONTHLY.reduce((s, m) => s + (m.kg2026 !== null ? m.days : 0), 0);
        const total2025YtdMatchedKg = LANDFILL_MONTHLY.reduce((s, m) => s + (m.kg2026 !== null ? m.kg2025 : 0), 0);
        const ytdYoyPct = round2(((total2026YtdKg - total2025YtdMatchedKg) / total2025YtdMatchedKg) * 100);

        const CLENRO_OFFICIAL_LANDFILL_DISPOSAL = {
            summary: {
                total2024Tons: 132500.00,
                total2025Kg,
                total2025Tons: round2(total2025Kg / 1000),
                total2026YtdKg,
                total2026YtdTons: round2(total2026YtdKg / 1000),
                days2026Ytd,
                ytdYoyPct,
                grandTotalDisposalKg: total2025Kg + total2026YtdKg,
                grandTotalDisposalTons: round2((total2025Kg + total2026YtdKg) / 1000),
                dailyAverage2025Tons: round2((total2025Kg / 1000) / 365),
                dailyAverage2026Tons: round2((total2026YtdKg / 1000) / days2026Ytd),
                calibratedAnnual2026Tons: CENSUS_TOTALS.annualTons
            },
            monthly: LANDFILL_MONTHLY
        };

        // Audited Biodegradable & Composting Dataset (fixed 2026 CMRF sum: 1,130.5 m³ exact)
        const cmrfMonthly2025 = [
            { m: 'January', cu_m: 121.0, sacks: 117.0 },
            { m: 'February', cu_m: 222.5, sacks: 105.0 },
            { m: 'March', cu_m: 208.5, sacks: 109.0 },
            { m: 'April', cu_m: 180.0, sacks: 84.0 },
            { m: 'May', cu_m: 155.0, sacks: 97.0 },
            { m: 'June', cu_m: 132.0, sacks: 100.0 },
            { m: 'July', cu_m: 194.5, sacks: 89.5 },
            { m: 'August', cu_m: 110.0, sacks: 110.0 },
            { m: 'September', cu_m: 89.5, sacks: 135.0 },
            { m: 'October', cu_m: 20.0, sacks: 103.0 },
            { m: 'November', cu_m: 45.5, sacks: 100.0 },
            { m: 'December', cu_m: 55.0, sacks: 75.0 }
        ];
        const cmrfMonthly2026 = [
            { m: 'January', cu_m: 70.0, sacks: 103.0 },
            { m: 'February', cu_m: 87.0, sacks: 103.0 },
            { m: 'March', cu_m: 146.0, sacks: 107.0 },
            { m: 'April', cu_m: 159.5, sacks: 110.0 },
            { m: 'May', cu_m: 152.0, sacks: 103.0 },
            { m: 'June', cu_m: 190.0, sacks: 103.0 },
            { m: 'July', cu_m: 132.0, sacks: 100.0 },
            { m: 'August', cu_m: 73.0, sacks: 102.0 },
            { m: 'September', cu_m: 121.0, sacks: 80.0 }
        ];

        const total2025CuM = round2(cmrfMonthly2025.reduce((s, r) => s + r.cu_m, 0));
        const total2025Sacks = round2(cmrfMonthly2025.reduce((s, r) => s + r.sacks, 0));
        const total2026YtdCuM = round2(cmrfMonthly2026.reduce((s, r) => s + r.cu_m, 0));
        const total2026YtdSacks = round2(cmrfMonthly2026.reduce((s, r) => s + r.sacks, 0));

        const scmar2025Bio = { gardenKg: 43754.96, foodKg: 74002.28, woodKg: 6366.10, otherKg: 17196.03 };
        scmar2025Bio.totalKg = round2(scmar2025Bio.gardenKg + scmar2025Bio.foodKg + scmar2025Bio.woodKg + scmar2025Bio.otherKg);
        const scmar2026Bio = { gardenKg: 93317.42, foodKg: 64904.23, woodKg: 10825.50, otherKg: 903.00 };
        scmar2026Bio.totalKg = round2(scmar2026Bio.gardenKg + scmar2026Bio.foodKg + scmar2026Bio.woodKg + scmar2026Bio.otherKg);

        const CLENRO_BIODEGRADABLE_DATA = {
            cmrfDagongZayas: {
                total2025CuM,
                total2025Sacks,
                total2026YtdCuM,
                total2026YtdSacks,
                combinedCuM: round2(total2025CuM + total2026YtdCuM),
                combinedSacks: round2(total2025Sacks + total2026YtdSacks),
                monthly2025: cmrfMonthly2025,
                monthly2026: cmrfMonthly2026
            },
            scmarComposting: {
                year2025: scmar2025Bio,
                year2026: scmar2026Bio,
                combinedKg: round2(scmar2025Bio.totalKg + scmar2026Bio.totalKg)
            }
        };

        // Audited Recyclables Dataset (fixed 2025 & 2026 stream total discrepancies)
        const streams2025 = [
            { category: 'Carton', kg: 98293.00 },
            { category: 'Paper (Papel)', kg: 94398.00 },
            { category: 'Iron (Metal)', kg: 87788.30 },
            { category: 'PET Bottles', kg: 28010.00 },
            { category: 'HDPE Plastic', kg: 15741.00 },
            { category: 'Tin Cans', kg: 14683.00 },
            { category: 'Alloy', kg: 12333.10 },
            { category: 'Glass Bottles', kg: 8361.05 },
            { category: 'Sack Containers', kg: 6449.17 },
            { category: 'Light Materials', kg: 3425.40 },
            { category: 'Monoblock Plastic', kg: 2425.00 },
            { category: 'Aluminum', kg: 1254.70 },
            { category: 'PVC Plastics', kg: 758.00 },
            { category: 'Wire & Cables', kg: 479.70 }
        ];
        const streams2026 = [
            { category: 'Metal / Iron', kg: 69865.30 },
            { category: 'Paper (Papel)', kg: 42004.00 },
            { category: 'Carton', kg: 38120.00 },
            { category: 'PET Bottles', kg: 15132.00 },
            { category: 'Tin Cans', kg: 9181.00 },
            { category: 'Plastic HDPE', kg: 8265.00 },
            { category: 'Glass Bottles', kg: 7744.35 },
            { category: 'Alloy', kg: 6298.70 },
            { category: 'Sack Containers', kg: 5367.00 },
            { category: 'Monoblock Plastic', kg: 4164.00 },
            { category: 'Lights / Electrical', kg: 3217.80 },
            { category: 'Aluminum Cans', kg: 508.80 },
            { category: 'Wire & Cables', kg: 156.39 }
        ];

        const cmrf2025TotalKg = round2(streams2025.reduce((s, r) => s + r.kg, 0));
        const cmrf2026TotalKg = round2(streams2026.reduce((s, r) => s + r.kg, 0));
        const scmar2025Rec = { plastics: 45135.24, bottles: 41701.99, cans: 35238.78, cartons: 116484.04, paper: 25738.10, others: 128834.77 };
        scmar2025Rec.totalKg = round2(scmar2025Rec.plastics + scmar2025Rec.bottles + scmar2025Rec.cans + scmar2025Rec.cartons + scmar2025Rec.paper + scmar2025Rec.others);
        const scmar2026Rec = { plastics: 19113.54, bottles: 110542.95, cans: 24821.93, cartons: 72266.55, paper: 9118.61, others: 78070.12 };
        scmar2026Rec.totalKg = round2(scmar2026Rec.plastics + scmar2026Rec.bottles + scmar2026Rec.cans + scmar2026Rec.cartons + scmar2026Rec.paper + scmar2026Rec.others);

        const CLENRO_RECYCLABLES_DATA = {
            cmrf2025TotalKg,
            cmrf2026TotalKg,
            streams2025,
            streams2026,
            scmar2025: scmar2025Rec,
            scmar2026: scmar2026Rec,
            combinedRecoveryKg: round2(cmrf2025TotalKg + cmrf2026TotalKg + scmar2025Rec.totalKg + scmar2026Rec.totalKg),
            combinedRecoveryTons: round2((cmrf2025TotalKg + cmrf2026TotalKg + scmar2025Rec.totalKg + scmar2026Rec.totalKg) / 1000)
        };

        // Normalize arbitrary barangay/zone strings to canonical names matching the 80 barangays + 2 market zones
        function normalizeLocationName(rawName) {
            const clean = String(rawName || '').trim();
            if (!clean) return 'Barangay 1';
            const lower = clean.toLowerCase();
            if (lower.includes('cogon')) return 'Cogon Market Zone';
            if (lower.includes('carmen') && lower.includes('market')) return 'Carmen Market Zone';
            const numMatch = clean.match(/^barangay\s*(\d+)\b/i);
            if (numMatch) {
                const n = parseInt(numMatch[1], 10);
                if (n >= 1 && n <= 40) return 'Barangay ' + n;
            }
            // Strip leading "Barangay " prefix for named barangays (e.g. "Barangay Lumbia" -> "Lumbia")
            const stripped = clean
                .replace(/^barangay\s+/i, '')
                .replace(/\s*\(monitored area\)\s*/i, '')
                .replace(/\s+corridor$/i, '')
                .trim();
            if (CDO_BARANGAY_BY_NAME[stripped.toLowerCase()]) {
                return CDO_BARANGAY_BY_NAME[stripped.toLowerCase()].name;
            }
            if (CDO_BARANGAY_BY_NAME[lower]) {
                return CDO_BARANGAY_BY_NAME[lower].name;
            }
            return clean;
        }

        function getLocationProfile(locName) {
            const canonical = normalizeLocationName(locName);
            const market = SPECIAL_MARKET_PROFILES.find(m => m.name.toLowerCase() === canonical.toLowerCase());
            if (market) return market;
            const brgy = CDO_BARANGAY_BY_NAME[canonical.toLowerCase()];
            if (brgy) return brgy;
            return {
                name: canonical,
                population: 0,
                sector: 'District 1',
                perCapitaKgDay: PER_CAPITA_KG_DAY,
                dailyKg: 0,
                dailyTons: 0,
                monthlyTons: 0,
                annualTons: 0,
                residualKg: 0,
                biodegradableKg: 0,
                recyclableKg: 0,
                specialKg: 0,
                tripsPerMonth: 4
            };
        }

        /**
         * Generate the recalibrated 2024–2026 historical pick-up baseline across ALL 82 locations
         * (2 Special Commercial Market Zones + all 80 Cagayan de Oro Barangays at 0.58 kg/capita/day).
         *
         * Each record represents a calibrated monthly-equivalent historical pick-up summary point for
         * 2024 (0.90x), 2025 (0.95x), and 2026 (1.00x at exact 0.58 kg/capita/day), preserving exact
         * per-trip averages against the 4.00t truck capacity benchmark.
         */
        function generateRecalibratedBaselineDataset() {
            const records = [];
            let id = 1;

            const yearFactors = [
                { year: '2024', factor: 0.90, monthOffset: 3, day: '15' },
                { year: '2025', factor: 0.95, monthOffset: 6, day: '18' },
                { year: '2026', factor: 1.00, monthOffset: 8, day: '22' }
            ];

            // 1. Special Commercial Market Zones (Cogon & Carmen)
            SPECIAL_MARKET_PROFILES.forEach((m, mIdx) => {
                const perTripBase = m.name.includes('Cogon') ? 6.53 : 5.97;
                yearFactors.forEach((yf, yIdx) => {
                    // 3 representative historical pick-up entries per year per market zone
                    const seasonalMultipliers = [0.92, 1.00, 1.12];
                    const months = ['02', '08', '10'];
                    seasonalMultipliers.forEach((sm, sIdx) => {
                        const tons = round2(perTripBase * yf.factor * sm);
                        records.push({
                            id: id++,
                            location_zone: m.name,
                            sector: 'Market Zone',
                            incident_date: `${yf.year}-${months[sIdx]}-${String(12 + mIdx * 4 + sIdx * 3).padStart(2, '0')}`,
                            waste_volume_m3: round2(tons * M3_PER_TON),
                            estimated_tonnage: tons,
                            trip_count: Math.round(m.tripsPerMonth / 3),
                            contractor_assigned: m.name.includes('Cogon') ? 'IPM CDO Urban Haulers' : 'City In-House Market Sweep Team',
                            source: 'calibrated_baseline'
                        });
                    });
                });
            });

            // 2. All 80 Cagayan de Oro Barangays calibrated directly to Population × 0.58 kg/capita/day
            CDO_BARANGAY_PROFILES.forEach((b, idx) => {
                // Calibrated monthly tonnage = dailyTons * 30; distributed over 3 representative annual logs
                // so total_tonnage per year matches 1-month representative haul cycle and avg payload = monthlyTons / tripsPerMonth
                const baseMonthlyTons = b.monthlyTons;
                const tripsPerMonth = b.tripsPerMonth;

                yearFactors.forEach((yf, yIdx) => {
                    const yrTons = round2(baseMonthlyTons * yf.factor);
                    const yrVol = round2(yrTons * M3_PER_TON);
                    const monthNum = ((idx + yf.monthOffset) % 10) + 1;
                    const hauler = b.sector === 'District 1'
                        ? 'IPM CDO Urban Haulers'
                        : (b.sector === 'District 2'
                            ? 'CLENRO District 2 Fleet'
                            : (b.sector === 'Hinterland / Upland'
                                ? 'Metrowaste Upland Partner'
                                : 'CLENRO Poblacion Feeder Unit'));

                    records.push({
                        id: id++,
                        location_zone: b.name,
                        sector: b.sector,
                        incident_date: `${yf.year}-${String(monthNum).padStart(2, '0')}-${yf.day}`,
                        waste_volume_m3: yrVol,
                        estimated_tonnage: yrTons,
                        trip_count: tripsPerMonth,
                        contractor_assigned: hauler,
                        source: 'calibrated_baseline'
                    });
                });
            });

            return records;
        }

        // Unified Operational Decision Rule Engine (used across Directives, Decision Matrix & Consolidated Analytics)
        function evaluateLocationDecision(row) {
            const avg = Number(row.avg_weight_t || 0);
            const dailyTons = Number(row.daily_tons || 0);
            const isMarket = row.sector === 'Market Zone' || row.type === 'Market Zone';
            const isUpland = row.sector === 'Hinterland / Upland';
            const isPoblacion = row.sector === 'Poblacion 1–40';
            const utilPct = Math.round((avg / TRUCK_TARGET_TONS) * 100);

            if (isMarket || avg >= 4.50 || dailyTons >= 20.0) {
                return {
                    priority: 'critical',
                    label: 'Critical Overcapacity',
                    badgeClass: 'badge-critical',
                    icon: '<span class="dss-status-dot dot-critical"></span>',
                    recommendation: isMarket
                        ? 'Deploy 6T Compactor & Secondary Market Sweep'
                        : 'Deploy 6T–8T Compactor & Dual Daily Trips',
                    rationale: `Calibrated at ${dailyTons.toFixed(2)} t/day (${row.population ? row.population.toLocaleString() + ' pop × 0.58 kg' : 'commercial market'}); avg payload ${avg.toFixed(2)} t/trip (${utilPct}% of 4.00t limit).`,
                    scheduleAction: isMarket ? 'Add Secondary Market Compactor Run' : 'Add Dual Daily Compactor Runs',
                    truckAction: 'Assign 6T–8T Heavy Compactor'
                };
            }

            if (avg >= 3.80 || dailyTons >= 10.0) {
                return {
                    priority: 'high',
                    label: 'High Volume Zone',
                    badgeClass: 'badge-high',
                    icon: '<span class="dss-status-dot dot-high"></span>',
                    recommendation: 'Upgrade Pick-Up Frequency to 4x/Week',
                    rationale: `High daily generation (${dailyTons.toFixed(2)} t/day · ${row.monthly_tons.toFixed(1)} t/mo) with ${avg.toFixed(2)} t/trip payload nearing 4.00t limit.`,
                    scheduleAction: 'Upgrade Weekly Frequency (4x/Week)',
                    truckAction: 'Assign Primary 4T–6T Compactor'
                };
            }

            if (avg >= 2.60 || dailyTons >= 3.0 || isUpland) {
                return {
                    priority: 'moderate',
                    label: isUpland ? 'Upland Dispatch' : 'Moderate Load',
                    badgeClass: 'badge-moderate',
                    icon: '<span class="dss-status-dot dot-moderate"></span>',
                    recommendation: isUpland
                        ? 'Maintain Scheduled 4T Dump Dispatch'
                        : 'Monitor Route Load & Feeder Support',
                    rationale: `Calibrated at ${dailyTons.toFixed(2)} t/day (${avg.toFixed(2)} t/trip, ${utilPct}% of 4.00t target).`,
                    scheduleAction: 'Review Route Dispatch Capacity',
                    truckAction: isUpland ? '4T Upland Dump Truck' : '4T Standard Dump / Compactor'
                };
            }

            return {
                priority: 'optimal',
                label: isPoblacion ? 'Optimal · Feeder Route' : 'Optimal Operations',
                badgeClass: 'badge-low',
                icon: '<span class="dss-status-dot dot-optimal"></span>',
                recommendation: isPoblacion
                    ? 'Optimal — 2T Mini-Dump Feeder Unit'
                    : 'Optimal — Maintain Current Route Capacity',
                rationale: `Calibrated at ${dailyTons.toFixed(2)} t/day (${avg.toFixed(2)} t/trip, ${utilPct}% of 4.00t cap) — well within operational capacity.`,
                scheduleAction: 'Maintain Existing Route Capacity',
                truckAction: isPoblacion ? '2T Mini-Dump Feeder' : 'Standard Route Truck'
            };
        }

        global.CLENRO_HISTORICAL_MODEL = {
            PER_CAPITA_KG_DAY,
            TRUCK_TARGET_TONS,
            M3_PER_TON,
            WASTE_COMPOSITION,
            CDO_BARANGAY_PROFILES,
            SPECIAL_MARKET_PROFILES,
            CENSUS_TOTALS,
            CLENRO_OFFICIAL_LANDFILL_DISPOSAL,
            CLENRO_BIODEGRADABLE_DATA,
            CLENRO_RECYCLABLES_DATA,
            normalizeLocationName,
            getLocationProfile,
            generateRecalibratedBaselineDataset,
            evaluateLocationDecision,
            round2,
            round3
        };
    })(typeof window !== 'undefined' ? window : globalThis);
