<?php
// Load WordPress if running outside WP
require_once( dirname(__FILE__) . '/wp-load.php' );

// Remote product ID

global $wpdb;

// Table name
$table_name = $wpdb->prefix . "old_products";


$results = $wpdb->get_results("SELECT * FROM {$table_name} WHERE `insert_status` = 0 LIMIT 1");

$old_id = $results[0]->product_id;

$id = $results[0]->id; // row ID from table


$remote_product_id = $old_id;

if(!empty($old_id)){

// 1. Fetch product data from remote API
$response = wp_remote_get("https://digithome.be/wp-json/wp/v2/product/{$remote_product_id}?_embed", ['timeout' => 20]);
if (is_wp_error($response)) {
    die('Error fetching remote product.');
}
$data = json_decode(wp_remote_retrieve_body($response), true);
if (empty($data['id'])) {
    die('Invalid product data.');
}

// 2. Extract main fields
$title   = wp_strip_all_tags($data['title']['rendered'] ?? '');
$slug    = sanitize_title($data['slug'] ?? '');
//$content = $data['content']['rendered'] ?? '';
$excerpt = $data['excerpt']['rendered'] ?? '';
$status  = $data['status'] ?? 'publish';


// --- Replace [vc_single_image ...] with <img> tags (remove everything inside) ---
$content = preg_replace_callback(
    '/\[vc_single_image[^\]]*image\s*=\s*[\"\'»«“”″]?(\d+).*?\]/u',
    function ($matches) {
        $img_id = intval($matches[1]);
        if ($img_id) {
            $img_url = wp_get_attachment_url($img_id); // ✅ Faster than remote call
            if ($img_url) {
                return '<img src="' . esc_url($img_url) . '" alt="">';
            }
        }
        return '';
    },
    $content
);



// --- Clean VC wrappers ---
$excerpt = preg_replace('/\[\/?(vc_row|vc_column|vc_column_text)[^\]]*\]/i', '', $excerpt);
$excerpt = preg_replace('/\[vc_[^\]]+\]/i', '', $excerpt);
$excerpt = preg_replace('/\[\/vc_[^\]]+\]/i', '', $excerpt);
$excerpt = preg_replace('/<p>\s*<\/p>/', '', $excerpt);
$excerpt = preg_replace('/\s+(style|alignment)=\s*["»][^"»]+["»]/u', '', $excerpt);

$content = preg_replace('/\[\/?(vc_row|vc_column|vc_column_text)[^\]]*\]/i', '', $content);
$content = preg_replace('/\[vc_row\]|\[\/vc_row\]/i', '', $content);
$content = preg_replace('/\[vc_column\]|\[\/vc_column\]/i', '', $content);
$content = preg_replace('/\[vc_column_text\]|\[\/vc_column_text\]/i', '', $content);

// Clean other WPBakery shortcodes
$content = preg_replace('/\[vc_[^\]]+\]/i', '', $content);
$content = preg_replace('/\[\/vc_[^\]]+\]/i', '', $content);
$content = preg_replace('/<p>\s*<\/p>/', '', $content);
// ✅ Clean WPBakery inline attributes like style= »vc_box_rounded » or alignment= »right »
$content = preg_replace('/\s+(style|alignment)=\s*["»][^"»]+["»]/u', '', $content);

// 3. Insert WooCommerce product
// ✅ First, check if product already exists (by remote ID meta)
    $existing = get_posts([
        'post_type'   => 'product',
        'meta_key'    => 'old_product_id',
        'meta_value'  => $remote_product_id,
        'numberposts' => 1,
        'fields'      => 'ids',
    ]);

    if (!empty($existing)) {
        // Product already exists → update instead
        $new_product_id = $existing[0];

        wp_update_post([
            'ID'           => $new_product_id,
            'post_title'   => $title,
            'post_name'    => $slug,
            //'post_excerpt' => $excerpt,
            'post_status'  => $status,
        ]);

        echo "♻️ Updated existing product ID {$new_product_id}<br>";
    } else {
        // Product does not exist → insert new
        $new_product_id = wp_insert_post([
            'post_title'   => $title,
            'post_name'    => $slug,
            //'post_excerpt' => $excerpt,
            'post_status'  => $status,
            'post_type'    => 'product',
        ]);

        if (is_wp_error($new_product_id)) {
            die('Failed to insert product.');
        }

        // Save custom metas
        update_post_meta($new_product_id, 'old_product', 'yes');
        update_post_meta($new_product_id, 'old_product_id', $remote_product_id);

        echo "✅ New product created: ID {$new_product_id}<br>";
    }


// 4. Set product categories (name + slug)
// ✅ Helper function to insert parent → child
    function insert_product_category_with_sub($parent_name, $parent_slug, $child_name = '', $child_slug = '') {
        // Check parent term properly
        $parent_term = term_exists($parent_slug, 'product_cat');
        if ($parent_term === 0 || $parent_term === null) {
            $parent_term = wp_insert_term(
                $parent_name,
                'product_cat',
                ['slug' => $parent_slug]
            );
        }

        $parent_id = is_array($parent_term) ? $parent_term['term_id'] : $parent_term;

        // If subcategory provided
        if (!empty($child_name) && !empty($child_slug)) {
            $child_term = term_exists($child_slug, 'product_cat');
            if ($child_term === 0 || $child_term === null) {
                $child_term = wp_insert_term(
                    $child_name,
                    'product_cat',
                    [
                        'slug'   => $child_slug,
                        'parent' => $parent_id
                    ]
                );
            } else {
                // If child exists but parent is different, update parent
                $child_id = is_array($child_term) ? $child_term['term_id'] : $child_term;
                $term_obj = get_term($child_id, 'product_cat');
                if ($term_obj && intval($term_obj->parent) !== intval($parent_id)) {
                    wp_update_term($child_id, 'product_cat', ['parent' => $parent_id]);
                }
            }

            return is_array($child_term) ? $child_term['term_id'] : $child_term;
        }

        return $parent_id;
    }


    function ensure_category_hierarchy($cat_id, &$cache = []) {
        if (isset($cache[$cat_id])) {
            return $cache[$cat_id];
        }

        // Fetch remote category data
        $response = wp_remote_get("https://digithome.be/wp-json/wp/v2/product_cat/{$cat_id}");
        if (is_wp_error($response)) return 0;

        $cat_data = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($cat_data['name']) || empty($cat_data['slug'])) return 0;

        // Ensure parent first
        $parent_id = 0;
        if (!empty($cat_data['parent'])) {
            $parent_id = ensure_category_hierarchy($cat_data['parent'], $cache);
        }

        // First, check by slug if the term exists
        $term = get_term_by('slug', $cat_data['slug'], 'product_cat');

        if ($term) {
            // Term exists, check parent
            if (intval($term->parent) !== intval($parent_id)) {
                wp_update_term($term->term_id, 'product_cat', ['parent' => $parent_id]);
            }
            $term_id = $term->term_id;
        } else {
            // Term does not exist, insert it
            $new_term = wp_insert_term(
                $cat_data['name'],
                'product_cat',
                [
                    'slug'   => $cat_data['slug'],
                    'parent' => $parent_id
                ]
            );
            if (is_wp_error($new_term)) return 0;
            $term_id = $new_term['term_id'];
        }

        $cache[$cat_id] = $term_id;
        return $term_id;
    }

// --- Insert product categories ---
    if (!empty($data['_embedded']['wp:term'][0])) {
        $categories = $data['_embedded']['wp:term'][0];
        $term_ids   = [];
        $cache      = [];

        foreach ($categories as $cat) {
            $term_id = ensure_category_hierarchy($cat['id'], $cache);
            if ($term_id) {
                $term_ids[] = $term_id;
            }
        }

        if (!empty($term_ids)) {
            wp_set_object_terms($new_product_id, array_unique($term_ids), 'product_cat');
        }
    }


// 5. Set product tags
    if (!empty($data['_embedded']['wp:term'][1])) {
        foreach ($data['_embedded']['wp:term'][1] as $tag) {
            $term = term_exists($tag['slug'], 'product_tag');
            if (!$term) {
                $term = wp_insert_term(
                    $tag['name'],
                    'product_tag',
                    array('slug' => $tag['slug'])
                );
            }
            if (!is_wp_error($term)) {
                wp_set_object_terms($new_product_id, intval($term['term_id']), 'product_tag', true);
            }
        }
    }

// taxonomy gamme-produits
    if (!empty($data['_embedded']['wp:term'][1])) {
        foreach ($data['_embedded']['wp:term'][1] as $tag) {
            // Get full tag data from WP REST API (to fetch description)
            $response = wp_remote_get("https://digithome.be/wp-json/wp/v2/product_tag/{$tag['id']}");
            
            if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) == 200) {
                $tag_data = json_decode(wp_remote_retrieve_body($response), true);
                $tag_description = isset($tag_data['description']) ? $tag_data['description'] : '';
            } else {
                $tag_description = '';
            }

            // Check if term exists in custom taxonomy
            $term = term_exists($tag['slug'], 'gamme-produits');
            if (!$term) {
                // Insert if not exist with description
                $term = wp_insert_term(
                    $tag['name'],
                    'gamme-produits',
                    array(
                        'slug'        => $tag['slug'],
                        'description' => $tag_description
                    )
                );
            }

            // Assign term to product
            if (!is_wp_error($term)) {
                wp_set_object_terms($new_product_id, intval($term['term_id']), 'gamme-produits', true);
            }
        }
    }


// 6. Featured image (from wp/v2 API — keep this if you want a fallback)
    if (!empty($data['_embedded']['wp:featuredmedia'][0]['source_url'])) {
        $image_url  = $data['_embedded']['wp:featuredmedia'][0]['source_url'];
        $image_id   = media_sideload_image($image_url, $new_product_id, $title, 'id');
        if (!is_wp_error($image_id)) {
            set_post_thumbnail($new_product_id, $image_id);

                // 2️⃣ Save same image to ACF field 'featured_image'
            update_field('featured_image', $image_id, $new_product_id);
        }
    }

/* 🚀 REPLACE your old Step 7 with this new WooCommerce API block */

// 7. Gallery images from WooCommerce API
$ck = 'ck_4dce68541f8e815a6ad74823da6e8b074711a673'; // your consumer key
$cs = 'cs_4fff78d0474839e6e224035720c2c3d84a14aa5d'; // your consumer secret

$wc_response = wp_remote_get(
    "https://digithome.be/wp-json/wc/v3/products/{$remote_product_id}?consumer_key={$ck}&consumer_secret={$cs}",
    ['timeout' => 20]
);

    if (!is_wp_error($wc_response)) {
        $wc_body = wp_remote_retrieve_body($wc_response);
        $wc_data = json_decode($wc_body, true);

        if (!empty($wc_data['images'])) {
            $gallery_ids = array();

            foreach ($wc_data['images'] as $index => $img) {
                if (!empty($img['src'])) {
                    $img_id = media_sideload_image($img['src'], $new_product_id, $img['name'] ?? '', 'id');
                    if (!is_wp_error($img_id)) {
                        if ($index === 0) {
                            // first image = featured
                            set_post_thumbnail($new_product_id, $img_id);
                        } else {
                            $gallery_ids[] = $img_id;
                        }
                    }
                }
            }

            if (!empty($gallery_ids)) {
                update_post_meta($new_product_id, '_product_image_gallery', implode(',', $gallery_ids));
            }
        }
    }


// 8. Product attributes from WooCommerce API
    if (!empty($wc_data['attributes'])) {
        $product_attributes = [];

        foreach ($wc_data['attributes'] as $index => $attr) {
            // Skip marques (we handle it separately in 7c)
            if (strtolower($attr['name']) === 'marques') {
                continue;
            }

            $attr_name = wc_sanitize_taxonomy_name($attr['name']); 
            $taxonomy  = 'pa_' . $attr_name;

            // If attribute taxonomy doesn't exist, create it
            if (!taxonomy_exists($taxonomy)) {
                wc_create_attribute([
                    'slug'         => $attr_name,
                    'name'         => ucfirst($attr_name),
                    'type'         => 'select',
                    'order_by'     => 'menu_order',
                    'has_archives' => false,
                ]);
                register_taxonomy(
                    $taxonomy,
                    'product',
                    ['hierarchical' => false, 'label' => ucfirst($attr_name)]
                );
            }

            $term_ids = [];
            foreach ($attr['options'] as $option) {
                $term = term_exists($option, $taxonomy);
                if (!$term) {
                    $term = wp_insert_term($option, $taxonomy);
                }
                if (!is_wp_error($term)) {
                    $term_ids[] = (int) $term['term_id'];
                }
            }

            if (!empty($term_ids)) {
                wp_set_object_terms($new_product_id, $term_ids, $taxonomy, false);

                $product_attributes[$taxonomy] = [
                    'name'         => $taxonomy,
                    'value'        => '',
                    'position'     => $index,
                    'is_visible'   => $attr['visible'] ? 1 : 0,
                    'is_variation' => $attr['variation'] ? 1 : 0,
                    'is_taxonomy'  => 1,
                ];
            }
        }

        if (!empty($product_attributes)) {
            update_post_meta($new_product_id, '_product_attributes', $product_attributes);
        }
    }

    // 9. Assign attribute "couleur" to custom taxonomy "colors"
    if (!empty($wc_data['attributes'])) {
        foreach ($wc_data['attributes'] as $attr) {
            if (strtolower($attr['name']) === 'couleur' && !empty($attr['options'])) {
                foreach ($attr['options'] as $option) {
                    // Create term if it does not exist
                    $term = term_exists($option, 'colors');
                    if (!$term) {
                        $term = wp_insert_term($option, 'colors');
                    }
                    // Assign to product
                    if (!is_wp_error($term)) {
                        wp_set_object_terms($new_product_id, (int) $term['term_id'], 'colors', true);
                    }
                }
            }
        }
    }


    if (!empty($wc_data['attributes'])) { 
        foreach ($wc_data['attributes'] as $attr) {        
            // Check if 'couleur' attribute exists
            if (strtolower($attr['name']) === 'couleur' && !empty($attr['options'])) { 
                foreach ($attr['options'] as $option) { 
                  
                    // Fetch term data from the API based on the color name (option)
                    $api_url = 'https://digithome.be/wp-json/wp/v2/pa_couleur?slug=' . sanitize_title($option); 
                    $response = wp_remote_get($api_url);

                    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) { 
                        $body = wp_remote_retrieve_body($response);
                        $terms = json_decode($body, true);                       
                        // Check if term is found in the API response
                        if (!empty($terms) && isset($terms[0]['id'])) {
                            $term_id = (int) $terms[0]['id']; // Get term ID from API response
                            $term_name = $terms[0]['name'];  // Get term name from API response
                            $color_image = isset($terms[0]['color_image']) ? $terms[0]['color_image'] : '';

                            // Debug: Check if term data is retrieved
                            error_log('Term ID from API: ' . $term_id);
                            error_log('Color Image URL from API: ' . $color_image);

                            if (!empty($color_image)) {
                                // Step 1: Download the image and upload it to the WordPress media library
                                $image_url = esc_url($color_image);
                                $image_data = file_get_contents($image_url);
                                
                                if ($image_data) {
                                    // Step 2: Generate a unique file name for the image
                                    $filename = basename($image_url);
                                    $upload_dir = wp_upload_dir(); // Get WordPress upload directory
                                    $file_path = $upload_dir['path'] . '/' . $filename;
                                    
                                    // Step 3: Save the image to the uploads directory
                                    file_put_contents($file_path, $image_data);

                                    // Step 4: Create attachment post
                                    $wp_filetype = wp_check_filetype($filename, null);
                                    $attachment = array(
                                        'guid' => $upload_dir['url'] . '/' . $filename,
                                        'post_mime_type' => $wp_filetype['type'],
                                        'post_title' => preg_replace('/\.[^.]+$/', '', $filename),
                                        'post_content' => '',
                                        'post_status' => 'inherit',
                                    );

                                    // Insert the attachment into the media library
                                    $attachment_id = wp_insert_attachment($attachment, $file_path);

                                    // Step 5: Generate attachment metadata and save it
                                    if (!is_wp_error($attachment_id)) {
                                        require_once(ABSPATH . 'wp-admin/includes/image.php');
                                        $attachment_metadata = wp_generate_attachment_metadata($attachment_id, $file_path);
                                        wp_update_attachment_metadata($attachment_id, $attachment_metadata);

                                        error_log('Attachment ID: ' . $attachment_id);  // Debug the attachment ID
                                         
                                        // Ensure this image is assigned to the term if not already
                                        $taxonomy = 'pa_couleur';   //new code by m 
                                        $term = term_exists($option, $taxonomy); //new code by m                                  
                                        if ($term && !is_wp_error($term)) {                                       
                                            $field_key = 'couleur_image'; // Your ACF field name                                       
                                           
                                            update_field($field_key, $attachment_id, $taxonomy . '_' . $term['term_id']);
                                            echo "✔ Term '{$option}' exists in {$taxonomy}, ID: {$term['term_id']}<br>";
                                        }   //new code by m  end                                        

                                    } else {
                                        error_log('Error inserting attachment.');
                                    }
                                } else {
                                    error_log('Error downloading the image: ' . $color_image);
                                }
                            } else {
                                error_log('No color image in response for term ' . $term_name);
                            }

                            // Now assign the term to the product
                            wp_set_object_terms($new_product_id, $term_id, 'pa_couleur', true);
                        } else {
                            error_log('Term not found in API response for option: ' . $option);
                        }
                    } else {
                        error_log('API request failed or response code not 200 for term: ' . $option);
                    }
                }
            }
        }
    }

// 10. Set product price (only for simple products)
    if (!empty($wc_data)) {

        // Simple product prices
        if ($wc_data['type'] === 'simple') {
            if (isset($wc_data['regular_price']) && $wc_data['regular_price'] !== '') {
                update_post_meta($new_product_id, '_regular_price', $wc_data['regular_price']);
            }

            if (isset($wc_data['sale_price']) && $wc_data['sale_price'] !== '') {
                update_post_meta($new_product_id, '_sale_price', $wc_data['sale_price']);
                update_post_meta($new_product_id, '_price', $wc_data['sale_price']);
            } elseif (isset($wc_data['regular_price']) && $wc_data['regular_price'] !== '') {
                update_post_meta($new_product_id, '_price', $wc_data['regular_price']);
            }
        }
    }



    // 10b. Stock management (WooCommerce stock sync)
    if (!empty($wc_data)) {

        // Enable stock management if product has stock quantity set
        if (isset($wc_data['manage_stock']) && $wc_data['manage_stock']) {
            update_post_meta($new_product_id, '_manage_stock', 'yes');
            
            // Quantity
            if (isset($wc_data['stock_quantity'])) {
                update_post_meta($new_product_id, '_stock', intval($wc_data['stock_quantity']));
            }

            // Backorders: no / notify / yes
            if (isset($wc_data['backorders'])) {
                update_post_meta($new_product_id, '_backorders', $wc_data['backorders']); 
            }
        } else {
            update_post_meta($new_product_id, '_manage_stock', 'no');
            delete_post_meta($new_product_id, '_stock'); // cleanup if no stock mgmt
        }

        // Stock status (in stock / out of stock / on backorder)
        if (isset($wc_data['stock_status'])) {
            update_post_meta($new_product_id, '_stock_status', $wc_data['stock_status']);
        }

        // Low stock threshold (optional)
        if (isset($wc_data['low_stock_amount'])) {
            update_post_meta($new_product_id, '_low_stock_amount', intval($wc_data['low_stock_amount']));
        }

        // ✅ Save product object so WooCommerce recalculates stock properly
        if (class_exists('WC_Product')) {
            $product_obj = wc_get_product($new_product_id);
            if ($product_obj) {
                $product_obj->save();
            }
        }
    }



    // 11. Assign Shipping Class + Package Weight
    if (!empty($wc_data['shipping_class'])) {
        // Try to find by slug
        $term = get_term_by('slug', $wc_data['shipping_class'], 'product_shipping_class');

        // If not found, create it
        if (!$term) {
            $new_term = wp_insert_term(
                ucfirst(str_replace('-', ' ', $wc_data['shipping_class'])),
                'product_shipping_class',
                ['slug' => $wc_data['shipping_class']]
            );
            if (!is_wp_error($new_term)) {
                $term_id = $new_term['term_id'];
            }
        } else {
            $term_id = $term->term_id;
        }

        // ✅ Assign shipping class to product
        if (!empty($term_id)) {
            wp_set_object_terms($new_product_id, (int) $term_id, 'product_shipping_class');
        }
    }

    // ✅ Set package weight (kg)
    if (!empty($wc_data['weight'])) {
        update_post_meta($new_product_id, '_weight', $wc_data['weight']);
    }



    // 12. Set product type dynamically
    $product_type = !empty($wc_data['type']) ? $wc_data['type'] : 'simple';
    wp_set_object_terms($new_product_id, $product_type, 'product_type');

    // 13. Handle variable product variations// 13b. Handle variable product variations
    if ($product_type === 'variable' && !empty($wc_data['variations'])) {
        foreach ($wc_data['variations'] as $remote_variation_id) {
            $var_response = wp_remote_get(
                "https://digithome.be/wp-json/wc/v3/products/{$remote_product_id}/variations/{$remote_variation_id}?consumer_key={$ck}&consumer_secret={$cs}",
                ['timeout' => 20]
            );

            if (!is_wp_error($var_response)) {
                $var_data = json_decode(wp_remote_retrieve_body($var_response), true);

                if (!empty($var_data['id'])) {
                    $variation_post = array(
                        'post_title'  => $title . ' - Variation',
                        'post_name'   => $slug . '-var-' . $var_data['id'],
                        'post_status' => 'publish',
                        'post_parent' => $new_product_id,
                        'post_type'   => 'product_variation',
                    );

                    $variation_id = wp_insert_post($variation_post);

                    if (!is_wp_error($variation_id)) {
                        // ✅ Set variation prices
                        if (isset($var_data['regular_price'])) {
                            update_post_meta($variation_id, '_regular_price', $var_data['regular_price']);
                        }
                        if (!empty($var_data['sale_price'])) {
                            update_post_meta($variation_id, '_sale_price', $var_data['sale_price']);
                            update_post_meta($variation_id, '_price', $var_data['sale_price']);
                        } elseif (isset($var_data['regular_price'])) {
                            update_post_meta($variation_id, '_price', $var_data['regular_price']);
                        }

                        // ✅ Assign variation attributes
                        if (!empty($var_data['attributes'])) {
                            foreach ($var_data['attributes'] as $v_attr) {
                                $taxonomy = 'pa_' . wc_sanitize_taxonomy_name($v_attr['name']);
                                $term     = get_term_by('name', $v_attr['option'], $taxonomy);

                                if ($term) {
                                    update_post_meta($variation_id, 'attribute_' . $taxonomy, $term->slug);
                                }
                            }
                        }

                        // ✅ Import variation image if available
                        if (!empty($var_data['image']['src'])) {
                            $var_img_url = $var_data['image']['src'];
                            $var_img_id  = media_sideload_image($var_img_url, $variation_id, $var_data['image']['name'] ?? '', 'id');
                            if (!is_wp_error($var_img_id)) {
                                update_post_meta($variation_id, '_thumbnail_id', $var_img_id);
                            }
                        }
                    }
                }
            }
        }
    }


// 14. Save cleaned content also into ACF flexible field
    $flexible_data = array();

    // Always try to add separateur from marques
    $marques_terms = wp_get_post_terms($new_product_id, 'marques');
    if (!empty($marques_terms) && !is_wp_error($marques_terms)) {
        $bloc_texts = [];
        foreach ($marques_terms as $term) {
            $marques_texte = get_field('texte', 'marques_' . $term->term_id);
            if (!empty($marques_texte)) {
                $bloc_texts[] = $marques_texte;
            }
        }
        if (!empty($bloc_texts)) {
            $flexible_data[] = array(
                'acf_fc_layout' => 'bloc_marques',
                'texte'         => implode('<br>', $bloc_texts), // merge all texts into 1 block
            );
        }
    }


    // ✅ Sync WooCommerce attribute "marque" to custom taxonomy "marques"
    if (!empty($wc_data['attributes'])) {
        foreach ($wc_data['attributes'] as $attr) {
            $attr_key = strtolower(wc_sanitize_taxonomy_name($attr['name']));

            // Only process "marque" attribute
            if ($attr_key !== 'marque' && $attr_key !== 'pa_marque' && $attr_key !== 'marques' && $attr_key !== 'pa_marques') {
                continue;
            }

            if (!empty($attr['options'])) {
                foreach ($attr['options'] as $option) {
                    // Create term if not exists in custom taxonomy "marques"
                    $term = term_exists($option, 'marques');
                    if (!$term) {
                        $term = wp_insert_term($option, 'marques');
                    }

                    if (!is_wp_error($term)) {
                        $term_id = (int) $term['term_id'];

                        // Assign product to "marques" taxonomy
                        wp_set_object_terms($new_product_id, [$term_id], 'marques', true);

                        // Save description (short desc or title)
                        $marques_text = !empty($wc_data['short_description'])
                            ? wp_strip_all_tags($wc_data['short_description'])
                            : $title;

                        // Update ACF field "texte" for the marque term
                        //update_field('texte', $marques_text, 'marques_' . $term_id);

                        // Update taxonomy description
                        wp_update_term($term_id, 'marques', [
                            'description' => $marques_text,
                        ]);
                    }
                }
            }
        }
    }


    // --- Detect <span class="rouge upper"> ... </span> in excerpt ---
    $assign_demo = 0;
    if (!empty($excerpt)) {
        if (preg_match('/<span[^>]*class="rouge upper"[^>]*>\s*<i[^>]*><\/i>\s*(.*?)<\/span>/is', $excerpt, $matches)) {
            $demo_text = trim(strip_tags($matches[1])); // Extracted text inside span

            if (!empty($demo_text)) {
                // ✅ Create/find term dynamically under "demonstration"
                $demo_term = term_exists($demo_text, 'demonstration');
                if (!$demo_term) {
                    $demo_term = wp_insert_term(
                        $demo_text,
                        'demonstration',
                        [
                            'slug'        => sanitize_title($demo_text),
                            'description' => $demo_text, // set description at creation
                        ]
                    );
                } else {
                    // ✅ If term already exists, update its description
                    if (!is_wp_error($demo_term)) {
                        $term_id = is_array($demo_term) ? $demo_term['term_id'] : $demo_term;
                        wp_update_term($term_id, 'demonstration', [
                            'description' => $demo_text,
                        ]);
                    }
                }

                if (!is_wp_error($demo_term)) {
                    $assign_demo = is_array($demo_term) ? (int) $demo_term['term_id'] : (int) $demo_term;
                }
            }
        }
    }

    // Later, after product creation
    if (!empty($assign_demo)) {
        wp_set_object_terms($new_product_id, $assign_demo, 'demonstration', true);
    }

    // --- Robust upsell / cross-sell mapping & assignment ---
    // Helper to map a remote ID -> local product ID (tries old_product_id meta)
    function map_remote_to_local( $remote_id ) {
        $local = get_posts([
            'post_type'   => 'product',
            'meta_key'    => 'old_product_id',
            'meta_value'  => (int) $remote_id,
            'numberposts' => 1,
            'fields'      => 'ids',
        ]);
        if (!empty($local)) return (int) $local[0];
        return 0;
    }

    $mapped_upsell_ids    = [];
    $pending_upsell_remote = [];
    $mapped_cross_ids     = [];
    $pending_cross_remote  = [];

    // Map upsells
    if (!empty($wc_data['upsell_ids']) && is_array($wc_data['upsell_ids'])) {
        foreach ($wc_data['upsell_ids'] as $rid) {
            $rid = (int)$rid;
            if (!$rid) continue;
            $local_id = map_remote_to_local($rid);
            if ($local_id) $mapped_upsell_ids[] = $local_id;
            else $pending_upsell_remote[] = $rid;
        }
    }

    // Map cross-sells
    if (!empty($wc_data['cross_sell_ids']) && is_array($wc_data['cross_sell_ids'])) {
        foreach ($wc_data['cross_sell_ids'] as $rid) {
            $rid = (int)$rid;
            if (!$rid) continue;
            $local_id = map_remote_to_local($rid);
            if ($local_id) $mapped_cross_ids[] = $local_id;
            else $pending_cross_remote[] = $rid;
        }
    }

    if ( class_exists( 'WC_Product' ) ) {

        // Get the product object by ID
        $product_obj = wc_get_product( $new_product_id );

        if ( $product_obj ) {

            if (!empty($mapped_upsell_ids)) {

                //$product_obj->set_upsell_ids( array_values( array_unique($mapped_upsell_ids) ) );
                // Remove duplicates and re-index array
                $unique_upsells = array_values( array_unique( $mapped_upsell_ids ) );

                // Set upsell IDs
                $product_obj->set_upsell_ids( $unique_upsells );
            }
            if (!empty($mapped_cross_ids)) {
                $unique_crosssells = array_values( array_unique( $mapped_cross_ids ) );

                // Set upsell IDs
                $product_obj->set_cross_sell_ids( $unique_crosssells );
               // $product_obj->set_cross_sell_ids( array_values( array_unique($mapped_cross_ids) ) );
            }        
            // Save changes to the product
            $product_obj->save();

            echo 'Upsells set successfully!';
        } else {
            echo 'Product not found.';
        }
    }
    echo "✅ New {$product_type} product created + ACF content imported: ID {$new_product_id}";

    $new_status = 1;       // new value for insert_status

    $wpdb->update(
        $table_name,
        [ 'insert_status' => $new_status ],   // columns to update
        [ 'id' => $id ],                      // WHERE condition
        [ '%d' ],                             // format for update values
        [ '%d' ]                              // format for where condition
    );

}