<?php
/*
Plugin Name: DagjeOpWeg - Horeca Importer met Google Places + Debug
Description: Importeert restaurants vanuit Overpass en vult aan met Google Places API data. Met uitgebreide debug info.
Version: 1.6
Author: Aiden Onyenwenu
*/

define('GOOGLE_PLACES_API_KEY', 'VUL HIER API KEY IN');

add_action('admin_menu', function () {
    add_menu_page('Horeca Import', 'Horeca Import', 'manage_options', 'horeca-import', 'dagjeopweg_horeca_import_page');
});

function dagjeopweg_horeca_import_page() {
    echo '<div class="wrap"><h1>Horeca Import</h1>';

    if (isset($_POST['import_restaurants'])) {
        $imported = dagjeopweg_import_restaurants();
        $count = count($imported);

        echo "<div class='notice notice-success'><p>Import voltooid! {$count} nieuw toegevoegd.</p>";
        if ($count) {
            echo "<ul style='margin-top:10px;'>";
            foreach ($imported as $name) {
                echo "<li>✅ {$name}</li>";
            }
            echo "</ul>";
        }
        echo "</div>";
    }

    if (isset($_POST['reset_restaurants'])) {
        $deleted = dagjeopweg_reset_imported();
        echo "<div class='notice notice-warning'><p>Reset voltooid! {$deleted} geïmporteerde horeca-gelegenheden verwijderd.</p></div>";
    }

    echo '<form method="post" style="margin-bottom: 20px;">
        <input type="submit" name="import_restaurants" class="button button-primary" value="Restaurants importeren">
    </form>';

    echo '<form method="post" onsubmit="return confirm(\'Weet je zeker dat je de zojuist geïmporteerde horeca-gelegenheden wilt verwijderen?\');">
        <input type="submit" name="reset_restaurants" class="button button-secondary" value="Reset net toegevoegde horeca-gelegenheden">
    </form></div>';
}

function dagjeopweg_bepaal_categorie_op_basis_van_naam($naam) {
    $naam_lc = strtolower($naam);
    $categorieen = [];

    if (strpos($naam_lc, 'sushi') !== false) $categorieen[] = 'Sushi';
    if (strpos($naam_lc, 'cafetaria') !== false || strpos($naam_lc, 'snackbar') !== false) $categorieen[] = 'Cafetaria';
    if (strpos($naam_lc, 'pizza') !== false || strpos($naam_lc, 'pizzeria') !== false) $categorieen[] = 'Pizza';
    if (strpos($naam_lc, 'bar') !== false || strpos($naam_lc, 'cafe') !== false || strpos($naam_lc, 'café') !== false) $categorieen[] = 'Uitgaan';

    return array_unique($categorieen);
}

function dagjeopweg_import_restaurants() {
    $imported = [];

    $query = <<<QUERY
[out:json];
area["name"="Eindhoven"]->.searchArea;
(
  node["amenity"="restaurant"](area.searchArea);
);
out body;
QUERY;

    $url = 'https://overpass-api.de/api/interpreter?data=' . urlencode($query);
    $response = wp_remote_get($url);

    if (is_wp_error($response)) return [];

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!isset($data['elements'])) return [];

    foreach ($data['elements'] as $element) {
        $name = $element['tags']['name'] ?? null;
        $address_osm = trim(
            ($element['tags']['addr:street'] ?? '') . ' ' .
            ($element['tags']['addr:housenumber'] ?? '') . ', ' .
            ($element['tags']['addr:postcode'] ?? '') . ' ' .
            ($element['tags']['addr:city'] ?? '')
        );

        if (!$name || !$address_osm) continue;

        $existing_post = new WP_Query([
            'post_type' => 'horeca-gelegenheid',
            'title' => $name,
            'posts_per_page' => 1,
            'post_status' => 'any',
            'fields' => 'ids',
        ]);

        if ($existing_post->have_posts()) continue;

        $place_id = zoek_google_places_data($name, $address_osm, GOOGLE_PLACES_API_KEY);

        $cat_names = dagjeopweg_bepaal_categorie_op_basis_van_naam($name);
        $cat_names[] = 'Restaurants';
        $cat_ids = array_map(function($cat_name) {
            $term = term_exists($cat_name, 'category');
            if (!$term) $term = wp_insert_term($cat_name, 'category');
            return is_array($term) ? $term['term_id'] : $term;
        }, $cat_names);

        $address = $address_osm;
        $lat = $element['lat'] ?? null;
        $lng = $element['lon'] ?? null;

        if (!$place_id) {
            $post_id = wp_insert_post([
                'post_title' => $name,
                'post_type' => 'horeca-gelegenheid',
                'post_status' => 'draft',
                'post_content' => '',
                'post_excerpt' => '',
                'post_category' => $cat_ids,
            ]);

            if (!is_wp_error($post_id)) {
                update_field('adres', $address, $post_id);
                update_field('telefoonnummer', $element['tags']['phone'] ?? '', $post_id);
                update_field('website', $element['tags']['website'] ?? '', $post_id);
                update_post_meta($post_id, '_dagjeopweg_imported', 1);

                if ($lat && $lng) {
                    update_field('google_maps_iframe', [
                        'address' => $address,
                        'lat'     => $lat,
                        'lng'     => $lng
                    ], $post_id);
                }

                $imported[] = $name;
            }
            continue;
        }

        $details = get_google_place_details($place_id, GOOGLE_PLACES_API_KEY);
        if (!$details) continue;

        $excerpt = $details['editorial_summary']['overview'] ?? ($details['name'] . ' - ' . ($details['formatted_address'] ?? ''));
        $excerpt = wp_trim_words($excerpt, 30, '...');

        $post_id = wp_insert_post([
            'post_title' => $name,
            'post_type' => 'horeca-gelegenheid',
            'post_status' => 'draft',
            'post_content' => '',
            'post_excerpt' => $excerpt,
            'post_category' => $cat_ids,
        ]);

        if (!is_wp_error($post_id)) {
            $address = $details['formatted_address'] ?? $address;
            $lat = $details['geometry']['location']['lat'] ?? null;
            $lng = $details['geometry']['location']['lng'] ?? null;

            update_field('adres', $address, $post_id);
            update_field('telefoonnummer', $details['formatted_phone_number'] ?? '', $post_id);
            update_field('website', $details['website'] ?? '', $post_id);
            update_post_meta($post_id, '_dagjeopweg_imported', 1);

            if (!empty($details['photos'][0]['photo_reference'])) {
                $image_url = get_google_place_photo_url($details['photos'][0]['photo_reference'], GOOGLE_PLACES_API_KEY);
                $image_id = dagjeopweg_download_and_attach_image($image_url, $post_id);
                if ($image_id) set_post_thumbnail($post_id, $image_id);
            }

            if ($lat && $lng) {
                update_field('google_maps_iframe', [
                    'address' => $address,
                    'lat'     => $lat,
                    'lng'     => $lng
                ], $post_id);
            }

            $imported[] = $name;
        }
    }

    return $imported;
}

function zoek_google_places_data($naam, $adres, $api_key) {
    $url = 'https://maps.googleapis.com/maps/api/place/findplacefromtext/json?';
    $args = [
        'input' => $naam . ' ' . $adres,
        'inputtype' => 'textquery',
        'fields' => 'place_id',
        'key' => $api_key,
    ];
    $response = wp_remote_get($url . http_build_query($args));
    if (is_wp_error($response)) return false;
    $data = json_decode(wp_remote_retrieve_body($response), true);
    return $data['candidates'][0]['place_id'] ?? false;
}

function get_google_place_details($place_id, $api_key) {
    $url = 'https://maps.googleapis.com/maps/api/place/details/json?';
    $args = [
        'place_id' => $place_id,
        'fields' => 'name,formatted_phone_number,formatted_address,website,photos,editorial_summary,geometry',
        'key' => $api_key,
    ];
    $response = wp_remote_get($url . http_build_query($args));
    if (is_wp_error($response)) return false;
    $data = json_decode(wp_remote_retrieve_body($response), true);
    return $data['result'] ?? false;
}

function get_google_place_photo_url($photo_reference, $api_key, $maxwidth = 800) {
    return 'https://maps.googleapis.com/maps/api/place/photo?' . http_build_query([
        'maxwidth' => $maxwidth,
        'photoreference' => $photo_reference,
        'key' => $api_key
    ]);
}

function dagjeopweg_download_and_attach_image($image_url, $post_id) {
    require_once ABSPATH . 'wp-admin/includes/image.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';

    $tmp = download_url($image_url);
    if (is_wp_error($tmp)) return false;

    $file = [
        'name' => basename(parse_url($image_url, PHP_URL_PATH)),
        'type' => mime_content_type($tmp),
        'tmp_name' => $tmp,
        'error' => 0,
        'size' => filesize($tmp),
    ];

    $id = media_handle_sideload($file, $post_id);
    if (is_wp_error($id)) {
        @unlink($tmp);
        return false;
    }

    return $id;
}

function dagjeopweg_reset_imported() {
    $posts = get_posts([
        'post_type' => 'horeca-gelegenheid',
        'posts_per_page' => -1,
        'post_status' => 'any',
        'meta_key' => '_dagjeopweg_imported',
        'meta_value' => '1',
        'fields' => 'ids',
    ]);

    $count = 0;
    foreach ($posts as $post_id) {
        wp_delete_post($post_id, true);
        $count++;
    }

    return $count;
}
