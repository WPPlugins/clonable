<?php

// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}

function clonable_echo_language_tags() {
    $tags = clonable_get_all_language_tags();

    foreach ($tags as $tag) {
        echo "<link rel=\"alternate\" hreflang=\"" . esc_attr($tag['hreflang']) . "\" href=\"" . esc_url($tag['href']) . "\" />\n";
    }
}

function clonable_get_all_language_tags() {
    $tags = [];

    $json = get_option('clonable_langtag_data');
    if ($json == null) return $tags;

    $data = json_decode($json)->data;

    if (isset($data->original)) {
        $href = clonable_get_href_for_site($data->original);
        $tags[] = [
            'href' => $href,
            'hreflang' => 'x-default',
        ];

        $tags[] = [
            'href' => $href,
            'hreflang' => $data->original->langcode,
        ];
    }

    if (isset($data->clones)) {
        foreach ($data->clones as $clone) {
            $href = clonable_get_href_for_site($clone);
            $tags[] = [
                'href' => $href,
                'hreflang' => $clone->langcode,
            ];
        }
    }


    return $tags;
}

function clonable_get_href_for_site($site) {
    global $wp;

    $domain = $site->domain;
    // Use fallback '/' for original site data, since there is no notion of subfolders there
    $original_subfolder = $site->original_subfolder ?? '/';
    $clone_subfolder = $site->clone_subfolder ?? '/';

    // Swap subfolder if necessary
    $path = strtok($_SERVER["REQUEST_URI"], '?');
    if (str_starts_with($path, $original_subfolder)) {
        $path = substr($path, strlen($original_subfolder));
        $path = $clone_subfolder . $path;
    }

    // Get query from url
    $query = strtok('?');
    if ($query === false) {
        $query = '';
    } else {
        $query = '?' . $query;
    }

    $url = "https://$domain$path";

    $debounceCounter = get_option("clonable_debounce_counter");
    // if debounceCounter is null or 0, then there were no error requests, and you shouldn't debounce
    if ($debounceCounter !== false && $debounceCounter !== 0) {
        $sample = 100; // default 9/100
        $sample -= $debounceCounter; // subtract debounceCounter from request chance percentage
        $shouldDebounce = rand(1, $sample);
        if ($shouldDebounce < 9) { // default debounce rate of 9% with a sample=100 and a maximum of 90% with sample=10
            return $url . $query;
        }
    }

    // Check if translated URLs are disabled. If so, return immediately
    $use_translated_urls = get_option('clonable_langtag_switch', true);
    if ($use_translated_urls == "off") {
        return $url . $query;
    }

    try {
        $transientKey = "clonable_ut_" . hash("sha256", $url);
        $cached_response = get_transient($transientKey);

        // check if cache is empty/expired, or random cache refresh chance hits,
        // if one of these conditions fulfills, the cache gets filled with new data
        if ($cached_response === false) {
            $cached_response = clonable_get_translated_url($url);
            if (empty($cached_response)) {
                clonable_handle_debounce_counter(true);
                return $url . $query;
            } else {
                $jitter = rand(1, 3600);
                set_transient($transientKey, $cached_response, 86400 + $jitter);
            }
        }
        clonable_handle_debounce_counter(false);
        return $cached_response . $query;
    } catch (Throwable $e) {
        // increase the debounceCounter when an error occurs during the url translation
        clonable_handle_debounce_counter(true);
        return $url . $query;
    }
}

function clonable_handle_debounce_counter($increment) {
    $debounceCounter = get_option('clonable_debounce_counter');
    if ($debounceCounter === false) {
        add_option('clonable_debounce_counter', 0);
        $debounceCounter = 0;
    }

    if ($increment) {
        // maximum decrease amount of 90, so request are not completely impossible
        // this will result in a maximum debounce chance of 9/10
        if ($debounceCounter < 90) {
            // Add one (to prevent being stuck at 0) and multiply by 1.2, this reaches 90 in about 16 steps
            $debounceCounter = min(90, (int)round(($debounceCounter + 1) * 1.2));
            update_option("clonable_debounce_counter", $debounceCounter);
        }
    } else {
        if ($debounceCounter <= 0) return;
        if ($debounceCounter <= 1) { // if debounceCounter = 1, set it to 0 instead of dividing it by 2
            $debounceCounter = 0;
        } else {
            $debounceCounter = (int)round($debounceCounter / 2);
        }
        update_option("clonable_debounce_counter", $debounceCounter);
    }
}

const CLONABLE_URL = "ut.api.clonable.net";

function clonable_get_translated_url($url) {
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => "http://" . CLONABLE_URL,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 1
    ]);
    curl_setopt($curl, CURLOPT_HEADERFUNCTION,
        function ($curl, $header) use (&$headers) {
            $length = strlen($header);
            $header = explode(":", $header, 2);
            if (count($header) < 2)
                return $length;

            $headers[strtolower(trim($header[0]))][] = trim($header[1]);
            return $length;
        }
    );

    // retrieve body from curl request
    $body = curl_exec($curl);
    if ($body === false) {
        throw new Exception(curl_error($curl));
    }

    curl_close($curl);

    //retrieve and decode the x-signature header
    $signature = base64_decode($headers['x-signature'][0]);
    $public_key = clonable_get_public_key();
    $ok = openssl_verify($body, $signature, $public_key, OPENSSL_ALGO_SHA256);
    $values = json_decode($body);

    if ($ok === 1) { // if verification is successful, return the result
        return $values->r;
    } else { // else return the original request
        return $values->o;
    }
}

function clonable_get_public_key($reset = false) {
    $public_key = get_option("clonable_public_key");
    if ($public_key === false || $reset) { // check if the public key is set
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => "https://" . CLONABLE_URL . "/public-key",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => array("Accept: text/plain"),
            CURLOPT_TIMEOUT => 1
        ]);
        // retrieve body from curl request
        $public_key = curl_exec($curl);
        if ($public_key === false) {
            throw new Exception(curl_error($curl));
        }

        curl_close($curl);
        if ($reset) {
            update_option("clonable_public_key", $public_key);
        } else {
            add_option("clonable_public_key", $public_key);
        }
    }
    return $public_key;
}

// Compatibility functions for wordpress < 5.9.0
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) {
        if ('' === $needle) {
            return true;
        }
        return 0 === strpos($haystack, $needle);
    }
}

if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle) {
        if ('' === $haystack && '' !== $needle) {
            return false;
        }
        $len = strlen($needle);
        return 0 === substr_compare($haystack, $needle, -$len, $len);
    }
}