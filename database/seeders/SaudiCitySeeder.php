<?php

namespace Database\Seeders;

use App\Models\City;
use App\Services\Cities\CityResolver;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

/**
 * Seeds all Saudi cities and governorates across all 13 administrative provinces
 * plus an "other" option for users outside Saudi Arabia.
 *
 * All 36 canonical codes from App\Services\Jobs\SaudiCities::CITIES are preserved
 * 1:1 so user profiles match job postings directly.
 */
class SaudiCitySeeder extends Seeder
{
    public const CACHE_KEY = 'mobile.cities.active.v1';

    /**
     * Administrative region slug for each of the 13 Saudi provinces.
     *
     * @var array<string, string>
     */
    public const PROVINCE_REGION_SLUGS = [
        'Riyadh Province' => 'riyadh_region',
        'Al-Qassim Province' => 'qassim_region',
        'Makkah Province' => 'makkah_region',
        'Madinah Province' => 'madinah_region',
        'Eastern Province' => 'eastern_region',
        'Tabuk Province' => 'tabuk_region',
        'Hail Province' => 'hail_region',
        'Al-Jouf Province' => 'jouf_region',
        'Northern Borders Province' => 'northern_borders_region',
        'Asir Province' => 'asir_region',
        'Jazan Province' => 'jazan_region',
        'Najran Province' => 'najran_region',
        'Al-Baha Province' => 'baha_region',
    ];

    /**
     * Metro cluster assignments for closely connected Saudi urban hubs.
     *
     * @var array<string, string>
     */
    public const METRO_CLUSTERS = [
        // Eastern Province Metro
        'dammam' => 'eastern_metro',
        'khobar' => 'eastern_metro',
        'dhahran' => 'eastern_metro',
        'qatif' => 'eastern_metro',
        'jubail' => 'eastern_metro',
        'ras_tanura' => 'eastern_metro',
        'saihat' => 'eastern_metro',
        'safwa' => 'eastern_metro',
        'tarout' => 'eastern_metro',
        'abqaiq' => 'eastern_metro',

        // Makkah / Jeddah Metro
        'jeddah' => 'makkah_metro',
        'mecca' => 'makkah_metro',
        'taif' => 'makkah_metro',
        'bahrah' => 'makkah_metro',
        'jumum' => 'makkah_metro',

        // Asir Metro
        'abha' => 'asir_metro',
        'khamis_mushait' => 'asir_metro',
        'ahad_rufaidah' => 'asir_metro',

        // Riyadh Metro
        'riyadh' => 'riyadh_metro',
        'diriyah' => 'riyadh_metro',
        'kharj' => 'riyadh_metro',
        'muzahmiyah' => 'riyadh_metro',
    ];

    /**
     * Explicit sort weights for major cities (higher = appears first in GET /api/cities).
     *
     * @var array<string, int>
     */
    public const SORT_WEIGHTS = [
        'riyadh' => 1000,
        'jeddah' => 950,
        'dammam' => 900,
        'khobar' => 880,
        'mecca' => 860,
        'medina' => 840,
        'remote' => 820,
        'dhahran' => 800,
        'taif' => 780,
        'abha' => 760,
        'khamis_mushait' => 740,
        'tabuk' => 720,
        'buraidah' => 700,
        'ahsa' => 680,
        'jubail' => 660,
        'hail' => 640,
        'jazan' => 620,
        'najran' => 600,
        'yanbu' => 580,
        'qatif' => 560,
        'hafar_albatin' => 540,
        'kharj' => 520,
        'baha' => 500,
        'arar' => 480,
        'sakaka' => 460,
        'neom' => 440,
        'unaizah' => 420,
        'qassim' => 400,
        'jouf' => 380,
        'alula' => 360,
        'diriyah' => 340,
        'other' => 1,
    ];

    public function run(): void
    {
        foreach (self::rows() as $row) {
            City::query()->updateOrCreate(
                ['code' => $row['code']],
                [
                    'slug' => $row['slug'],
                    'name_ar' => $row['name_ar'],
                    'name_en' => $row['name_en'],
                    'region' => $row['region'],
                    'region_slug' => $row['region_slug'],
                    'metro_slug' => $row['metro_slug'],
                    'province_ar' => $row['province_ar'],
                    'province_en' => $row['province_en'],
                    'synonyms' => $row['synonyms'],
                    'aliases' => $row['aliases'],
                    'sort_weight' => $row['sort_weight'],
                    'is_active' => true,
                    'sort_order' => $row['sort_order'],
                ],
            );
        }

        Cache::forget(self::CACHE_KEY);
        Cache::forget('api.cities.active.v1');
        Cache::forget(CityResolver::CACHE_KEY);
    }

    /**
     * @return list<array{
     *     code: string,
     *     slug: string,
     *     name_ar: string,
     *     name_en: string,
     *     region: string,
     *     region_slug: string,
     *     metro_slug: ?string,
     *     province_ar: ?string,
     *     province_en: ?string,
     *     synonyms: list<string>,
     *     aliases: list<string>,
     *     sort_weight: int,
     *     sort_order: int,
     * }>
     */
    public static function rows(): array
    {
        $riyadhProv = ['منطقة الرياض', 'Riyadh Province'];
        $qassimProv = ['منطقة القصيم', 'Al-Qassim Province'];
        $makkahProv = ['منطقة مكة المكرمة', 'Makkah Province'];
        $madinahProv = ['منطقة المدينة المنورة', 'Madinah Province'];
        $easternProv = ['المنطقة الشرقية', 'Eastern Province'];
        $tabukProv = ['منطقة تبوك', 'Tabuk Province'];
        $hailProv = ['منطقة حائل', 'Hail Province'];
        $joufProv = ['منطقة الجوف', 'Al-Jouf Province'];
        $northernBordersProv = ['منطقة الحدود الشمالية', 'Northern Borders Province'];
        $asirProv = ['منطقة عسير', 'Asir Province'];
        $jazanProv = ['منطقة جازان', 'Jazan Province'];
        $najranProv = ['منطقة نجران', 'Najran Province'];
        $bahaProv = ['منطقة الباحة', 'Al-Baha Province'];

        $specs = [
            // --- Major Saudi cities first (low sort_order) ---
            ['riyadh', 'الرياض', 'Riyadh', 'central', $riyadhProv, ['الرياض', 'riyadh', 'ar riyad'], 10],
            ['jeddah', 'جدة', 'Jeddah', 'western', $makkahProv, ['جدة', 'جده', 'jeddah', 'jiddah'], 20],
            ['dammam', 'الدمام', 'Dammam', 'eastern', $easternProv, ['الدمام', 'dammam', 'ad dammam'], 30],
            ['khobar', 'الخبر', 'Khobar', 'eastern', $easternProv, ['الخبر', 'khobar', 'al khobar', 'al-khobar'], 40],
            ['mecca', 'مكة المكرمة', 'Makkah', 'western', $makkahProv, ['مكة', 'مكة المكرمة', 'مكه', 'mecca', 'makkah'], 50],
            ['medina', 'المدينة المنورة', 'Madinah', 'western', $madinahProv, ['المدينة', 'المدينة المنورة', 'المدينه المنوره', 'medina', 'madinah', 'al madinah'], 60],
            ['dhahran', 'الظهران', 'Dhahran', 'eastern', $easternProv, ['الظهران', 'dhahran', 'dharan'], 70],
            ['taif', 'الطائف', 'Taif', 'western', $makkahProv, ['الطائف', 'taif', 'at taif'], 80],
            ['abha', 'أبها', 'Abha', 'southern', $asirProv, ['أبها', 'ابها', 'abha'], 90],
            ['khamis_mushait', 'خميس مشيط', 'Khamis Mushait', 'southern', $asirProv, ['خميس مشيط', 'khamis mushait', 'khamis mushayt'], 100],
            ['tabuk', 'تبوك', 'Tabuk', 'northern', $tabukProv, ['تبوك', 'tabuk'], 110],
            ['buraidah', 'بريدة', 'Buraidah', 'central', $qassimProv, ['بريدة', 'بريده', 'buraidah', 'buraydah'], 120],
            ['ahsa', 'الأحساء', 'Al-Ahsa', 'eastern', $easternProv, ['الأحساء', 'الاحساء', 'الهفوف', 'المبرز', 'ahsa', 'alahsa', 'al ahsa', 'al-ahsa', 'hofuf', 'hafuf', 'mubarraz'], 130],
            ['jubail', 'الجبيل', 'Jubail', 'eastern', $easternProv, ['الجبيل', 'jubail', 'al jubail'], 140],
            ['hail', 'حائل', 'Hail', 'northern', $hailProv, ['حائل', 'حايل', 'hail', "ha'il"], 150],
            ['jazan', 'جازان', 'Jazan', 'southern', $jazanProv, ['جازان', 'جيزان', 'jazan', 'jizan', 'gizan'], 160],
            ['najran', 'نجران', 'Najran', 'southern', $najranProv, ['نجران', 'najran'], 170],
            ['yanbu', 'ينبع', 'Yanbu', 'western', $madinahProv, ['ينبع', 'yanbu', 'yanbu al bahr'], 180],
            ['qatif', 'القطيف', 'Qatif', 'eastern', $easternProv, ['القطيف', 'qatif', 'al qatif'], 190],
            ['hafar_albatin', 'حفر الباطن', 'Hafar Al-Batin', 'eastern', $easternProv, ['حفر الباطن', 'hafar al batin', 'hafr al batin', 'hafar al-batin'], 200],
            ['kharj', 'الخرج', 'Al-Kharj', 'central', $riyadhProv, ['الخرج', 'kharj', 'al kharj', 'al-kharj'], 210],
            ['baha', 'الباحة', 'Al-Baha', 'southern', $bahaProv, ['الباحة', 'الباحه', 'al baha', 'albaha', 'al-baha'], 220],
            ['arar', 'عرعر', 'Arar', 'northern', $northernBordersProv, ['عرعر', 'arar'], 230],
            ['sakaka', 'سكاكا', 'Sakaka', 'northern', $joufProv, ['سكاكا', 'sakaka'], 240],
            ['neom', 'نيوم', 'NEOM', 'northern', $tabukProv, ['نيوم', 'neom'], 250],
            ['unaizah', 'عنيزة', 'Unaizah', 'central', $qassimProv, ['عنيزة', 'عنيزه', 'unaizah', 'onizah'], 260],
            ['qassim', 'القصيم', 'Al-Qassim', 'central', $qassimProv, ['القصيم', 'qassim', 'al qassim', 'al-qassim'], 270],
            ['jouf', 'الجوف', 'Al-Jouf', 'northern', $joufProv, ['الجوف', 'jouf', 'al jouf', 'al-jouf', 'al jawf'], 280],
            ['alula', 'العلا', 'AlUla', 'western', $madinahProv, ['العلا', 'alula', 'al ula', 'al-ula'], 290],
            ['diriyah', 'الدرعية', 'Diriyah', 'central', $riyadhProv, ['الدرعية', 'الدرعيه', 'diriyah', 'ad diriyah'], 300],
            ['remote', 'عن بُعد', 'Remote', 'remote', [null, null], ['عن بعد', 'عن بُعد', 'عمل عن بعد', 'عمل عن بُعد', 'العمل عن بعد', 'العمل عن بُعد', 'remote', 'work from home', 'wfh', 'anywhere'], 305],

            // --- Central: Riyadh Province ---
            ['majmaah', 'المجمعة', 'Al-Majmaah', 'central', $riyadhProv, ['المجمعة', 'المجمعه', 'majmaah', 'al majmaah'], 310],
            ['dawadmi', 'الدوادمي', 'Al-Dawadmi', 'central', $riyadhProv, ['الدوادمي', 'dawadmi', 'ad dawadimi'], 320],
            ['zulfi', 'الزلفي', 'Al-Zulfi', 'central', $riyadhProv, ['الزلفي', 'zulfi', 'az zulfi'], 330],
            ['shaqra', 'شقراء', 'Shaqra', 'central', $riyadhProv, ['شقراء', 'shaqra'], 340],
            ['afif', 'عفيف', 'Afif', 'central', $riyadhProv, ['عفيف', 'afif'], 350],
            ['quwayiyah', 'القويعية', 'Al-Quwayiyah', 'central', $riyadhProv, ['القويعية', 'القويعيه', 'quwayiyah', 'al quwayiyah'], 360],
            ['wadi_aldawasir', 'وادي الدواسر', 'Wadi Al-Dawasir', 'central', $riyadhProv, ['وادي الدواسر', 'wadi al dawasir', 'wadi ad dawasir'], 370],
            ['aflaj', 'الأفلاج', 'Al-Aflaj', 'central', $riyadhProv, ['الأفلاج', 'الافلاج', 'ليلى', 'aflaj', 'al aflaj', 'layla'], 380],
            ['muzahmiyah', 'المزاحمية', 'Al-Muzahmiyah', 'central', $riyadhProv, ['المزاحمية', 'المزاحميه', 'muzahmiyah'], 390],
            ['dilam', 'الدلم', 'Al-Dilam', 'central', $riyadhProv, ['الدلم', 'dilam', 'ad dilam'], 400],
            ['hawta_bani_tamim', 'حوطة بني تميم', 'Howtat Bani Tamim', 'central', $riyadhProv, ['حوطة بني تميم', 'hawta bani tamim', 'howtat bani tamim'], 410],
            ['sulayyil', 'السليل', 'As-Sulayyil', 'central', $riyadhProv, ['السليل', 'sulayyil', 'as sulayyil'], 420],
            ['rumah', 'رماح', 'Rumah', 'central', $riyadhProv, ['رماح', 'rumah'], 430],
            ['huraymila', 'حريملاء', 'Huraymila', 'central', $riyadhProv, ['حريملاء', 'huraymila'], 440],
            ['thadiq', 'ثادق', 'Thadiq', 'central', $riyadhProv, ['ثادق', 'thadiq'], 450],
            ['ghat', 'الغاط', 'Al-Ghat', 'central', $riyadhProv, ['الغاط', 'ghat', 'al ghat'], 460],
            ['hariq', 'الحريق', 'Al-Hariq', 'central', $riyadhProv, ['الحريق', 'hariq', 'al hariq'], 470],
            ['marat', 'مرات', 'Marat', 'central', $riyadhProv, ['مرات', 'marat'], 480],
            ['dirma', 'ضرما', 'Dhurma', 'central', $riyadhProv, ['ضرما', 'ضرماء', 'dhurma', 'dirma'], 490],

            // --- Central: Qassim Province ---
            ['rass', 'الرس', 'Ar Rass', 'central', $qassimProv, ['الرس', 'rass', 'ar rass'], 500],
            ['bukayriyah', 'البكيرية', 'Al-Bukayriyah', 'central', $qassimProv, ['البكيرية', 'البكيريه', 'bukayriyah', 'al bukayriyah'], 510],
            ['badaya', 'البدائع', 'Al-Badayea', 'central', $qassimProv, ['البدائع', 'البدايع', 'badaya', 'al badayea'], 520],
            ['mithnab', 'المذنب', 'Al-Mithnab', 'central', $qassimProv, ['المذنب', 'mithnab', 'al mithnab'], 530],
            ['riyadh_alkhabra', 'رياض الخبراء', 'Riyadh Al-Khabra', 'central', $qassimProv, ['رياض الخبراء', 'riyadh al khabra'], 540],
            ['uyun_aljawa', 'عيون الجواء', 'Uyun Al-Jawa', 'central', $qassimProv, ['عيون الجواء', 'uyun al jawa'], 550],
            ['asyah', 'الأسياح', 'Al-Asyah', 'central', $qassimProv, ['الأسياح', 'الاسياح', 'asyah'], 560],
            ['nabhaniyah', 'النبهانية', 'Al-Nabhaniyah', 'central', $qassimProv, ['النبهانية', 'النبهانيه', 'nabhaniyah'], 570],
            ['shamasiah', 'الشماسية', 'Ash-Shimasiyah', 'central', $qassimProv, ['الشماسية', 'الشماسيه', 'shamasiah'], 580],
            ['uqlat_alsuqur', 'عقلة الصقور', 'Uqlat As-Suqur', 'central', $qassimProv, ['عقلة الصقور', 'uqlat al suqur'], 590],

            // --- Western: Makkah Province ---
            ['rabigh', 'رابغ', 'Rabigh', 'western', $makkahProv, ['رابغ', 'rabigh'], 600],
            ['thuwal', 'ثول', 'Thuwal', 'western', $makkahProv, ['ثول', 'thuwal'], 610],
            ['kaec', 'مدينة الملك عبدالله الاقتصادية', 'King Abdullah Economic City', 'western', $makkahProv, ['مدينة الملك عبدالله الاقتصادية', 'kaec', 'king abdullah economic city'], 620],
            ['qunfudhah', 'القنفذة', 'Al-Qunfudhah', 'western', $makkahProv, ['القنفذة', 'القنفذه', 'qunfudhah', 'al qunfudhah'], 630],
            ['lith', 'الليث', 'Al-Lith', 'western', $makkahProv, ['الليث', 'lith', 'al lith'], 640],
            ['khulais', 'خليص', 'Khulais', 'western', $makkahProv, ['خليص', 'khulais'], 650],
            ['jumum', 'الجموم', 'Al-Jumum', 'western', $makkahProv, ['الجموم', 'jumum', 'al jumum'], 660],
            ['bahrah', 'بحرة', 'Bahrah', 'western', $makkahProv, ['بحرة', 'بحره', 'bahrah'], 670],
            ['khurmah', 'الخرمة', 'Al-Khurmah', 'western', $makkahProv, ['الخرمة', 'الخرمه', 'khurmah', 'al khurmah'], 680],
            ['turbah', 'تربة', 'Turbah', 'western', $makkahProv, ['تربة', 'تربه', 'turbah'], 690],
            ['ranyah', 'رنية', 'Ranyah', 'western', $makkahProv, ['رنية', 'رنيه', 'ranyah'], 700],
            ['kamil', 'الكامل', 'Al-Kamil', 'western', $makkahProv, ['الكامل', 'kamil', 'al kamil'], 710],
            ['adham', 'أضم', 'Adham', 'western', $makkahProv, ['أضم', 'اضم', 'adham'], 720],
            ['maysan', 'ميسان', 'Maysan', 'western', $makkahProv, ['ميسان', 'maysan'], 730],
            ['muwayh', 'المويه', 'Al-Muwayh', 'western', $makkahProv, ['المويه', 'muwayh'], 740],

            // --- Western: Madinah Province ---
            ['badr', 'بدر', 'Badr', 'western', $madinahProv, ['بدر', 'badr'], 750],
            ['khaybar', 'خيبر', 'Khaybar', 'western', $madinahProv, ['خيبر', 'khaybar'], 760],
            ['mahd_aldhahab', 'مهد الذهب', 'Mahd Al-Dhahab', 'western', $madinahProv, ['مهد الذهب', 'mahd al dhahab'], 770],
            ['hinakiyah', 'الحناكية', 'Al-Hinakiyah', 'western', $madinahProv, ['الحناكية', 'الحناكيه', 'hinakiyah'], 780],
            ['ais', 'العيص', 'Al-Ais', 'western', $madinahProv, ['العيص', 'ais', 'al ais'], 790],
            ['wadi_alfara', 'وادي الفرع', 'Wadi Al-Fara', 'western', $madinahProv, ['وادي الفرع', 'wadi al fara'], 800],

            // --- Eastern: Eastern Province ---
            ['khafji', 'الخفجي', 'Khafji', 'eastern', $easternProv, ['الخفجي', 'khafji', 'al khafji'], 810],
            ['ras_tanura', 'رأس تنورة', 'Ras Tanura', 'eastern', $easternProv, ['رأس تنورة', 'راس تنوره', 'ras tanura'], 820],
            ['abqaiq', 'بقيق', 'Abqaiq', 'eastern', $easternProv, ['بقيق', 'abqaiq', 'buqayq'], 830],
            ['saihat', 'سيهات', 'Saihat', 'eastern', $easternProv, ['سيهات', 'saihat'], 840],
            ['safwa', 'صفوى', 'Safwa', 'eastern', $easternProv, ['صفوى', 'safwa'], 850],
            ['tarout', 'تاروت', 'Tarout', 'eastern', $easternProv, ['تاروت', 'tarout', 'tarut'], 860],
            ['nairiyah', 'النعيرية', 'An-Nairiyah', 'eastern', $easternProv, ['النعيرية', 'النعيريه', 'nairiyah', 'an nairiyah'], 870],
            ['qaryat_alulya', 'قرية العليا', 'Qaryat Al-Ulya', 'eastern', $easternProv, ['قرية العليا', 'qaryat al ulya'], 880],
            ['udayd', 'العديد', 'Al-Udayd', 'eastern', $easternProv, ['العديد', 'udayd', 'al udayd'], 890],

            // --- Northern: Tabuk, Hail, Al-Jouf & Northern Borders ---
            ['duba', 'ضباء', 'Duba', 'northern', $tabukProv, ['ضباء', 'duba'], 900],
            ['wajh', 'الوجه', 'Al-Wajh', 'northern', $tabukProv, ['الوجه', 'wajh', 'al wajh'], 910],
            ['umluj', 'أملج', 'Umluj', 'northern', $tabukProv, ['أملج', 'املج', 'umluj'], 920],
            ['haql', 'حقل', 'Haql', 'northern', $tabukProv, ['حقل', 'haql'], 930],
            ['tayma', 'تيماء', 'Tayma', 'northern', $tabukProv, ['تيماء', 'tayma'], 940],
            ['qurayyat', 'القريات', 'Al-Qurayyat', 'northern', $joufProv, ['القريات', 'qurayyat', 'al qurayyat'], 950],
            ['dumat_aljandal', 'دومة الجندل', 'Dumat Al-Jandal', 'northern', $joufProv, ['دومة الجندل', 'دومه الجندل', 'dumat al jandal'], 960],
            ['tabarjal', 'طبرجل', 'Tabarjal', 'northern', $joufProv, ['طبرجل', 'tabarjal'], 970],
            ['rafha', 'رفحاء', 'Rafha', 'northern', $northernBordersProv, ['رفحاء', 'rafha'], 980],
            ['turaif', 'طريف', 'Turaif', 'northern', $northernBordersProv, ['طريف', 'turaif'], 990],
            ['uwayqilah', 'العويقيلة', 'Al-Uwayqilah', 'northern', $northernBordersProv, ['العويقيلة', 'العويقيله', 'uwayqilah'], 1000],
            ['baqaa', 'بقعاء', 'Baqaa', 'northern', $hailProv, ['بقعاء', 'baqaa'], 1010],
            ['ghazalah', 'الغزالة', 'Al-Ghazalah', 'northern', $hailProv, ['الغزالة', 'الغزاله', 'ghazalah'], 1020],
            ['shinan', 'الشنان', 'Ash-Shinan', 'northern', $hailProv, ['الشنان', 'shinan'], 1030],
            ['shamli', 'الشملي', 'Ash-Shamli', 'northern', $hailProv, ['الشملي', 'shamli'], 1040],

            // --- Southern: Asir, Jazan, Najran & Al-Baha ---
            ['bisha', 'بيشة', 'Bisha', 'southern', $asirProv, ['بيشة', 'بيشه', 'bisha'], 1050],
            ['muhayil', 'محايل عسير', 'Muhayil Asir', 'southern', $asirProv, ['محايل', 'محايل عسير', 'muhayil', 'mahayel'], 1060],
            ['namas', 'النماص', 'Al-Namas', 'southern', $asirProv, ['النماص', 'namas', 'al namas'], 1070],
            ['tanomah', 'تنومة', 'Tanomah', 'southern', $asirProv, ['تنومة', 'تنومه', 'tanomah'], 1080],
            ['ahad_rufaidah', 'أحد رفيدة', 'Ahad Rufaidah', 'southern', $asirProv, ['أحد رفيدة', 'احد رفيده', 'ahad rufaidah'], 1090],
            ['sarat_abidah', 'سراة عبيدة', 'Sarat Abidah', 'southern', $asirProv, ['سراة عبيدة', 'سراه عبيده', 'sarat abidah'], 1100],
            ['dhahran_aljanoub', 'ظهران الجنوب', 'Dhahran Al-Janoub', 'southern', $asirProv, ['ظهران الجنوب', 'dhahran al janoub'], 1110],
            ['rijal_almaa', 'رجال ألمع', 'Rijal Almaa', 'southern', $asirProv, ['رجال ألمع', 'رجال المع', 'rijal almaa'], 1120],
            ['majardah', 'المجاردة', 'Al-Majardah', 'southern', $asirProv, ['المجاردة', 'المجارده', 'majardah'], 1130],
            ['tathlith', 'تثليث', 'Tathlith', 'southern', $asirProv, ['تثليث', 'tathlith'], 1140],
            ['balqarn', 'بلقرن', 'Balqarn', 'southern', $asirProv, ['بلقرن', 'سبت العلايا', 'balqarn'], 1150],
            ['bariq', 'بارق', 'Bariq', 'southern', $asirProv, ['بارق', 'bariq'], 1160],
            ['sabya', 'صبيا', 'Sabya', 'southern', $jazanProv, ['صبيا', 'sabya'], 1170],
            ['abu_arish', 'أبو عريش', 'Abu Arish', 'southern', $jazanProv, ['أبو عريش', 'ابو عريش', 'abu arish'], 1180],
            ['samtah', 'صامطة', 'Samtah', 'southern', $jazanProv, ['صامطة', 'صامطه', 'samtah'], 1190],
            ['ahad_almasarihah', 'أحد المسارحة', 'Ahad Al-Masarihah', 'southern', $jazanProv, ['أحد المسارحة', 'احد المسارحه', 'ahad al masarihah'], 1200],
            ['darb', 'الدرب', 'Al-Darb', 'southern', $jazanProv, ['الدرب', 'darb', 'ad darb'], 1210],
            ['baish', 'بيش', 'Baish', 'southern', $jazanProv, ['بيش', 'baish'], 1220],
            ['damad', 'ضمد', 'Damad', 'southern', $jazanProv, ['ضمد', 'damad'], 1230],
            ['farasan', 'فرسان', 'Farasan', 'southern', $jazanProv, ['فرسان', 'farasan'], 1240],
            ['al_arda', 'العارضة', 'Al-Aridah', 'southern', $jazanProv, ['العارضة', 'العارضه', 'al aridah'], 1250],
            ['al_dair', 'الدائر', 'Al-Dair', 'southern', $jazanProv, ['الدائر', 'بني مالك', 'al dair'], 1260],
            ['fayfa', 'فيفاء', 'Fayfa', 'southern', $jazanProv, ['فيفاء', 'فيفا', 'fayfa'], 1270],
            ['sharurah', 'شرورة', 'Sharurah', 'southern', $najranProv, ['شرورة', 'شروره', 'sharurah'], 1280],
            ['hubuna', 'حبونا', 'Hubuna', 'southern', $najranProv, ['حبونا', 'hubuna'], 1290],
            ['badr_aljanoub', 'بدر الجنوب', 'Badr Al-Janoub', 'southern', $najranProv, ['بدر الجنوب', 'badr al janoub'], 1300],
            ['yadmah', 'يدمة', 'Yadamah', 'southern', $najranProv, ['يدمة', 'يدمه', 'yadamah'], 1310],
            ['thar', 'ثار', 'Thar', 'southern', $najranProv, ['ثار', 'thar'], 1320],
            ['khubash', 'خباش', 'Khubash', 'southern', $najranProv, ['خباش', 'khubash'], 1330],
            ['baljurashi', 'بلجرشي', 'Baljurashi', 'southern', $bahaProv, ['بلجرشي', 'baljurashi'], 1340],
            ['mandaq', 'المندق', 'Al-Mandaq', 'southern', $bahaProv, ['المندق', 'mandaq', 'al mandaq'], 1350],
            ['mikhwa', 'المخواة', 'Al-Mikhwa', 'southern', $bahaProv, ['المخواة', 'المخواه', 'mikhwa', 'al mikhwa'], 1360],
            ['aqiq', 'العقيق', 'Al-Aqiq', 'southern', $bahaProv, ['العقيق', 'aqiq', 'al aqiq'], 1370],
            ['qilwah', 'قلوة', 'Qilwah', 'southern', $bahaProv, ['قلوة', 'قلوه', 'qilwah'], 1380],
            ['qura', 'القرى', 'Al-Qura', 'southern', $bahaProv, ['القرى', 'qura', 'al qura'], 1390],

            // --- Other / Outside Saudi Arabia ---
            ['other', 'أخرى / خارج السعودية', 'Other / Outside Saudi Arabia', 'other', [null, null], ['أخرى', 'اخرى', 'خارج السعودية', 'other', 'outside saudi arabia', 'international'], 9999],
        ];

        $rows = [];
        foreach ($specs as [$code, $nameAr, $nameEn, $region, $province, $synonyms, $sortOrder]) {
            $regionSlug = $province[1] !== null
                ? (self::PROVINCE_REGION_SLUGS[$province[1]] ?? $region)
                : $region;

            $rows[] = [
                'code' => $code,
                'slug' => $code,
                'name_ar' => $nameAr,
                'name_en' => $nameEn,
                'region' => $region,
                'region_slug' => $regionSlug,
                'metro_slug' => self::METRO_CLUSTERS[$code] ?? null,
                'province_ar' => $province[0],
                'province_en' => $province[1],
                'synonyms' => $synonyms,
                'aliases' => $synonyms,
                'sort_weight' => self::SORT_WEIGHTS[$code] ?? 100,
                'sort_order' => $sortOrder,
            ];
        }

        return $rows;
    }
}
