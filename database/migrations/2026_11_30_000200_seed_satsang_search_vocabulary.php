<?php

use App\Models\SystemSetting;
use Illuminate\Database\Migrations\Migration;

/**
 * A starting vocabulary for search, in the words this archive is actually
 * described in.
 *
 * Settings -> Search has carried synonym and alias groups since v02.00, and
 * two of them were configured by hand. The October review found that a
 * Gujarati spelling returned nothing; the 18 November recheck confirmed the
 * one configured alias then worked - and that Hindi "अहमदाबाद" still returned
 * none, "was not in the observed saved alias group". The mechanism was never
 * the problem. The list was empty.
 *
 * So the list is filled: prasangs, mandirs, places, people and media words, in
 * Gujarati, in English transliteration and, where people are likely to type
 * it, in Devanagari. This is deliberately not an AI feature. It is exact, it
 * costs nothing per search, it works the moment it is saved, and an
 * administrator can read every line of it and correct it - which is more than
 * can be said for a model guessing at a mandir's name.
 *
 * Nothing here is imposed. Groups already configured are kept and only
 * widened: a group that shares a word with one of these gains the words it was
 * missing, and keeps the ones it had. Nothing is ever removed.
 *
 * Aliases are the same thing written another way - script and spelling.
 * Synonyms are different words for the same thing. That is the split the two
 * switches in Settings -> Search already make, and each can be turned off on
 * its own.
 */
return new class extends Migration
{
    private const MAX_GROUPS = 50;
    private const MAX_WORDS = 10;

    /** The same thing, written another way. */
    private const ALIASES = [
        // Prasang and utsav
        ['અન્નકૂટ', 'Annakut', 'Annakoot', 'अन्नकूट'],
        ['ગુરુપૂર્ણિમા', 'Gurupurnima', 'Guru Purnima', 'Gurupoornima', 'गुरुपूर्णिमा'],
        ['દિવાળી', 'Diwali', 'Divali', 'Deepavali', 'दिवाली'],
        ['જન્માષ્ટમી', 'Janmashtami', 'Janmasthami', 'जन्माष्टमी'],
        ['રામનવમી', 'Ram Navmi', 'Ramnavami', 'रामनवमी'],
        ['હોળી', 'Holi', 'होली'],
        ['ધુળેટી', 'Dhuleti', 'Dhuletti'],
        ['શરદ પૂર્ણિમા', 'Sharad Purnima', 'Sharad Poonam'],
        ['નૂતન વર્ષ', 'Nutan Varsh', 'બેસતું વર્ષ', 'New Year'],
        ['પાટોત્સવ', 'Patotsav', 'Patotsava'],
        ['મૂર્તિ પ્રતિષ્ઠા', 'Murti Pratishtha', 'Murti Pratistha'],
        ['મહોત્સવ', 'Mahotsav', 'Mahotsava'],
        ['ઉત્સવ', 'Utsav', 'Utsava', 'उत्सव'],

        // What happens at them
        ['સત્સંગ', 'Satsang', 'सत्संग'],
        ['સભા', 'Sabha', 'सभा'],
        ['કથા', 'Katha', 'कथा'],
        ['આરતી', 'Aarti', 'Arti', 'आरती'],
        ['દર્શન', 'Darshan', 'दर्शन'],
        ['પૂજા', 'Puja', 'Pooja', 'पूजा'],
        ['કીર્તન', 'Kirtan', 'Keertan', 'कीर्तन'],
        ['ધૂન', 'Dhun', 'धुन'],
        ['પ્રવચન', 'Pravachan', 'प्रवचन'],

        // Places
        ['અમદાવાદ', 'Ahmedabad', 'Amdavad', 'अहमदाबाद'],
        ['વાસણા', 'Vasna', 'Vasana', 'वासणा'],
        ['સુરત', 'Surat', 'सूरत'],
        ['વડોદરા', 'Vadodara', 'Baroda', 'वडोदरा'],
        ['રાજકોટ', 'Rajkot', 'राजकोट'],
        ['ભાવનગર', 'Bhavnagar', 'भावनगर'],
        ['ગાંધીનગર', 'Gandhinagar', 'गांधीनगर'],
        ['મુંબઈ', 'Mumbai', 'Bombay', 'मुंबई'],
        ['ગુજરાત', 'Gujarat', 'गुजरात'],
        ['મંદિર', 'Mandir', 'मंदिर'],

        // People
        ['ગુરુજી', 'Guruji', 'गुरुजी'],
        ['સ્વામી', 'સ્વામીજી', 'Swami', 'Swamiji', 'स्वामी'],
        ['મહારાજ', 'Maharaj', 'महाराज'],
        ['સંત', 'Sant', 'संत'],
        ['હરિભક્ત', 'Haribhakta', 'Haribhakt'],
        ['બાપા', 'Bapa', 'बापा'],
        ['સ્વામિનારાયણ', 'Swaminarayan', 'Swaminarayana', 'स्वामिनारायण'],

        // What the file is
        ['ફોટો', 'તસવીર', 'Photo', 'Photograph', 'फोटो'],
        ['વિડિયો', 'વીડિયો', 'Video', 'वीडियो'],
        ['ઓડિયો', 'ઑડિયો', 'Audio', 'ऑडियो'],
        ['દસ્તાવેજ', 'Document', 'दस्तावेज'],
    ];

    /** Different words for the same thing. */
    private const SYNONYMS = [
        ['SMVS', 'Swaminarayan Mandir Vasna', 'Swaminarayan Mandir Vasna Sanstha'],
        ['AV', 'Audio Video', 'Audio-Video'],
        ['પ્રસંગ', 'Prasang', 'Event', 'Occasion'],
        ['Utsav', 'Mahotsav', 'Festival', 'Celebration'],
        ['મંદિર', 'Mandir', 'Temple'],
        ['યુવક', 'Yuvak', 'Yuva', 'Youth'],
        ['બાળ', 'Bal', 'Children', 'Kids'],
        ['મહિલા', 'Mahila', 'Women'],
        ['પ્રવચન', 'Pravachan', 'Discourse', 'Talk'],
        ['સંસ્થા', 'Sanstha', 'Organisation', 'Organization'],
        ['કાર્યાલય', 'Karyalay', 'Office'],
        ['વિભાગ', 'Vibhag', 'Department'],
    ];

    public function up(): void
    {
        $settings = SystemSetting::valueFor('search.settings', []);
        if (!$settings) return; // nothing configured yet; the defaults will do

        $settings['alias_groups'] = $this->merge($settings['alias_groups'] ?? [], self::ALIASES);
        $settings['synonym_groups'] = $this->merge($settings['synonym_groups'] ?? [], self::SYNONYMS);

        SystemSetting::put('search.settings', $settings);
    }

    public function down(): void
    {
        // Not reversed. By the time anyone rolls back, an administrator may
        // have edited these lines, and there is no way to tell which were ours.
    }

    /**
     * Add what is missing without disturbing what is there.
     *
     * A proposed group that shares any word with an existing one widens that
     * group instead of competing with it - so a hand-made
     * "અમદાવાદ / Ahmedabad / Amdavad" simply gains "अहमदाबाद".
     *
     * @param array<int,array<int,string>> $existing
     * @param array<int,array<int,string>> $proposed
     * @return array<int,array<int,string>>
     */
    private function merge(array $existing, array $proposed): array
    {
        $groups = [];
        foreach ($existing as $group) {
            $words = $this->clean((array) $group);
            if ($words) $groups[] = $words;
        }

        foreach ($proposed as $group) {
            $words = $this->clean($group);
            if (!$words) continue;

            $at = $this->groupSharingAWord($groups, $words);
            if ($at !== null) {
                $groups[$at] = array_slice($this->unique(array_merge($groups[$at], $words)), 0, self::MAX_WORDS);
                continue;
            }
            if (count($groups) >= self::MAX_GROUPS) break;
            $groups[] = array_slice($words, 0, self::MAX_WORDS);
        }

        return array_values($groups);
    }

    /** @param array<int,array<int,string>> $groups @param array<int,string> $words */
    private function groupSharingAWord(array $groups, array $words): ?int
    {
        $needles = array_map(fn ($w) => mb_strtolower($w), $words);
        foreach ($groups as $index => $group) {
            foreach ($group as $word) {
                if (in_array(mb_strtolower($word), $needles, true)) return $index;
            }
        }
        return null;
    }

    /** @return array<int,string> */
    private function clean(array $words): array
    {
        return $this->unique(array_values(array_filter(
            array_map(fn ($w) => mb_substr(trim((string) $w), 0, 120), $words),
            fn ($w) => $w !== ''
        )));
    }

    /** @return array<int,string> */
    private function unique(array $words): array
    {
        $seen = [];
        foreach ($words as $word) {
            $key = mb_strtolower($word);
            if (!isset($seen[$key])) $seen[$key] = $word;
        }
        return array_values($seen);
    }
};
