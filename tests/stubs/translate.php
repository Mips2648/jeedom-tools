<?php

if (!class_exists('translate')) {
    /** Minimal stub of the Jeedom core class used by Mips\JeedomTools\__(). */
    class translate {
        /** @var string language returned by getLanguage() */
        public static $language = 'fr_FR';

        public static function getLanguage() {
            return self::$language;
        }
    }
}
