<?php

// app/Helpers/initials_helper.php
// Initials for the round letter avatars: initials() for people (My Profile, the Owner's and Staff's
// sidebar footer, Manage Accounts); company_initials() for supplier companies (the Supplier's
// My Profile and sidebar footer).

if (! function_exists('initials')) {
    /**
     * First letter of the first and the last word, upper case: "Real Owner" → "RO".
     * Middle words (e.g. "D." in "Richelle D. Paras") are never used; one word gives one letter
     * ("J." → "J"). Dots and other marks around a word are ignored. Multibyte-safe ("Ñoño Reyes" → "ÑR").
     * An empty name gives "".
     */
    function initials(?string $name): string
    {
        $words = [];
        foreach (preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $core = preg_replace('/[^\p{L}\p{N}]+/u', '', $word);
            if ($core !== null && $core !== '') {
                $words[] = $core;
            }
        }
        if ($words === []) {
            return '';
        }

        $letter = static fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1));

        return count($words) === 1 ? $letter($words[0]) : $letter($words[0]) . $letter($words[count($words) - 1]);
    }
}

if (! function_exists('company_initials')) {
    /**
     * First letter of the first TWO words, upper case: "Tactical Gear Philippines Inc." → "TG".
     * Words with no letter or digit ("&", "-") are skipped ("Quiapo Embroidery & Patches Co." → "QE");
     * dots and other marks around a word are ignored. One word gives its first two letters
     * ("Acme" → "AC"). Multibyte-safe. An empty name gives "".
     */
    function company_initials(?string $name): string
    {
        $words = [];
        foreach (preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $core = preg_replace('/[^\p{L}\p{N}]+/u', '', $word);
            if ($core !== null && $core !== '') {
                $words[] = $core;
            }
        }
        if ($words === []) {
            return '';
        }

        return count($words) === 1
            ? mb_strtoupper(mb_substr($words[0], 0, 2))
            : mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
    }
}
