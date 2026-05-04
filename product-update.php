<?php
require_once(dirname(__FILE__) . '/wp-load.php');


function import_image_from_url($image_url, $post_id = 0) {
    require_once(ABSPATH . 'wp-admin/includes/file.php');
    require_once(ABSPATH . 'wp-admin/includes/media.php');
    require_once(ABSPATH . 'wp-admin/includes/image.php');

    // Check if image already exists in WP
    $attachment_id = attachment_url_to_postid($image_url);
    if ($attachment_id) return $attachment_id;

    // Download image temporarily
    $tmp = download_url($image_url);
    if (is_wp_error($tmp)) return 0;

    $file_array = [
        'name'     => basename($image_url),
        'tmp_name' => $tmp,
    ];

    $attachment_id = media_handle_sideload($file_array, $post_id);
    if (is_wp_error($attachment_id)) {
        @unlink($tmp);
        return 0;
    }
    return $attachment_id;
}


// Remote product ID

global $wpdb;

// Table name
$table_name = $wpdb->prefix . "old_products";


$results = $wpdb->get_results("SELECT * FROM {$table_name} WHERE insert_status = 1 AND acf_status = 0 LIMIT 1");

$old_id = $results[0]->product_id;

$id = $results[0]->id; // row ID from table

$product_id = $old_id;

// get murqee image 
$consumer_key    = 'ck_4dce68541f8e815a6ad74823da6e8b074711a673';
$consumer_secret = 'cs_4fff78d0474839e6e224035720c2c3d84a14aa5d';

// Step 1: Get product data via REST API
$product_api_url = "https://digithome.be/wp-json/wc/v3/products/{$product_id}?consumer_key={$consumer_key}&consumer_secret={$consumer_secret}";
$response = wp_remote_get($product_api_url);

if (is_wp_error($response)) {
    die('Product request error: ' . $response->get_error_message());
}

$data = json_decode(wp_remote_retrieve_body($response), true);
if (!is_array($data)) {
    die('Invalid product JSON response: ' . htmlspecialchars(wp_remote_retrieve_body($response)));
}

// Step 2: Get selected Marque term ID
$term_id = 0;
if (!empty($data['attributes'])) {
    foreach ($data['attributes'] as $attr) {
        if ($attr['slug'] === 'pa_marque') {
            $term_id = $attr['option_ids'][0] ?? 0;
            break;
        }
    }
}

if (!$term_id) {
    die('No Marque term found for this product.');
}

// Step 3: Get term data via REST API
$term_api_url = "https://digithome.be/wp-json/wp/v2/pa_marque/{$term_id}";
$term_response = wp_remote_get($term_api_url);

if (is_wp_error($term_response)) {
    die('Term request error: ' . $term_response->get_error_message());
}

$term_data = json_decode(wp_remote_retrieve_body($term_response), true);
if (!is_array($term_data)) {
    die('Invalid term JSON response: ' . htmlspecialchars(wp_remote_retrieve_body($term_response)));
}

// Step 4: Extract name, description, and image
$marque_name = $term_data['name'] ?? '';
$marque_desc_raw = $term_data['description'] ?? '';

// Parse image from description (if any)
$marque_image = '';
if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $marque_desc_raw, $match)) {
    $marque_image = $match[1];
}

// Remove HTML image from description to get clean content
$marque_desc_text = trim(strip_tags($marque_desc_raw));

// Step 5: Output as array
$marque_info = [
    'name'    => $marque_name,
    'image'   => $marque_image,
    'content' => $marque_desc_text,
];

//Get post_id from meta key
$post_id = $wpdb->get_var( $wpdb->prepare(
    "SELECT post_id 
     FROM {$wpdb->postmeta} 
     WHERE meta_key = 'old_product_id' 
       AND meta_value = %s 
     LIMIT 1",
    $old_id
) );

if ( !empty($old_id) && !empty($post_id) ) {

$response = wp_remote_get("https://digithome.be/wp-json/wp/v2/product/{$product_id}", ['timeout' => 15]);

if (is_wp_error($response)) {
    return '<div>Error fetching content.</div>';
}

$body = wp_remote_retrieve_body($response);
$data = json_decode($body, true);
$content = $data['content']['rendered'] ?? '';
$structured_data = [];
$last_review_main_title = '';

// Clean content
$content = str_replace(['«','»','“','”','′','″','&Prime;'], '"', $content);
$content = preg_replace('/<p>\s*(\[.*?\])\s*<\/p>/', '$1', $content);

// 🔹 Split by [vc_row] blocks
preg_match_all('/\[vc_row.*?\](.*?)\[\/vc_row\]/s', $content, $rows);

if (!empty($rows[1])) {
    foreach ($rows[1] as $row_content) {
        $row_clean = trim($row_content);

        /*MP4 video array start*/

             // 🔸 Detect and extract any <video> tags with .mp4 sources
        preg_match_all('/<video[^>]*src=["\']([^"\']+\.mp4)["\'][^>]*>/i', $row_clean, $videoMatches);
        if (!empty($videoMatches[1])) {
            $mp4_urls = array_map('esc_url', $videoMatches[1]);

            // ✅ Push to structured data as MP4 block for ACF 'texte'
            foreach ($mp4_urls as $mp4) {
                $structured_data[] = [
                    'Texte'     => '', // keep empty text if none
                    'video_url' => $mp4,
                ];
            }

            // Optional: if you don’t want other handlers to process this row
            continue;
        }
          /*MP4 video array end*/


         // 🔸 Check if this row has exactly 2 vc_single_image shortcodes
        // 🔸 Detect all images in this row
        //multiple images start
        if (preg_match_all('/\[vc_single_image[^\]]*\]/u', $row_clean, $imgMatches) && count($imgMatches[0]) >= 2) {

            // ✅ Extract blockquotes (reviews)
            preg_match_all('/<blockquote[^>]*cite=["\']([^"\']+)["\'][^>]*>\s*<p>(.*?)<\/p>/isu', $row_clean, $reviewMatches, PREG_SET_ORDER);

            // ✅ Get main title if available
            if (preg_match('/<h2[^>]*class=["\']ruban["\'][^>]*>\s*<strong>(.*?)<\/strong>/isu', $row_clean, $titleMatch)) {
                $last_review_main_title = trim(strip_tags($titleMatch[1]));
            }

            // ✅ If row also contains blockquote (review-like) content → treat as slider
            if (!empty($reviewMatches)) {

                $slider_items = [];
                $i = 0;

                foreach ($reviewMatches as $review) {
                    $review_title = trim(strip_tags($review[1]));     // from cite=""
                    $review_content = trim(strip_tags($review[2]));   // inner <p>
                    $review_image = '';

                    // Match corresponding image by order
                    if (!empty($imgMatches[0][$i])) {
                        if (preg_match('/image\s*=\s*[\'"]?(\d+)[\'"]?/u', $imgMatches[0][$i], $m)) {
                            $image_id = $m[1];
                            $img_response = wp_remote_get("https://digithome.be/wp-json/wp/v2/media/{$image_id}");
                            if (!is_wp_error($img_response)) {
                                $img_body = wp_remote_retrieve_body($img_response);
                                $img_data = json_decode($img_body, true);
                                if (!empty($img_data['source_url'])) {
                                    $review_image = esc_url($img_data['source_url']);
                                }
                            }
                        }
                    }

                    $slider_items[] = [
                        'review-title'   => $review_title,
                        'review-content' => $review_content,
                        'review-image'   => $review_image,
                    ];
                    $i++;
                }

                if (!empty($slider_items)) {
                    $structured_data[] = [
                        'slider-main-title' => $last_review_main_title ?? '',
                        'slider'            => $slider_items,
                    ];
                }

            } else {
                // ✅ Otherwise → treat as multiple_images_combined (logos, awards)
                $multiple_images_urls = [];
                foreach ($imgMatches[0] as $img_shortcode) {
                    if (preg_match('/image\s*=\s*[\'"]?(\d+)[\'"]?/u', $img_shortcode, $m)) {
                        $image_id = $m[1];
                        $img_response = wp_remote_get("https://digithome.be/wp-json/wp/v2/media/{$image_id}");
                        if (!is_wp_error($img_response)) {
                            $img_body = wp_remote_retrieve_body($img_response);
                            $img_data = json_decode($img_body, true);
                            if (!empty($img_data['source_url'])) {
                                $multiple_images_urls[] = esc_url($img_data['source_url']);
                            }
                        }
                    }
                }

                if (!empty($multiple_images_urls)) {
                    $structured_data[] = [
                        'multiple_images_combined' => $multiple_images_urls,
                    ];
                }
            }

            // ✅ Skip further processing for this row
            continue;
        }
        //multiple images end
        
        // 🔹 Capture <h2 class="ruban">
        if (preg_match('/<h2 class="ruban">.*?<strong>(.*?)<\/strong>.*?<\/h2>/s', $row_clean, $h2Match)) {
            $last_review_main_title = trim(html_entity_decode($h2Match[1]));
        }

        // Split by vc_column
        preg_match_all('/\[vc_column.*?\](.*?)\[\/vc_column\]/s', $row_clean, $columns);

        if (!empty($columns[1])) {
            $cols = [];
            $multiple_images_urls = []; // collect if row has only images
            $only_images = true; // flag
            $slider_items = [];

            foreach ($columns[1] as $col_content) {
                $col_content = trim($col_content);

                // Skip separators and empty columns
                if (stripos($col_content, '[vc_separator') !== false || $col_content === '' || $col_content === '&nbsp;') {
                    continue;
                }

                // Handle vc_gallery type="nivo"
                if (stripos($col_content, '[vc_gallery') !== false) {
                    $shortcode_clean = str_replace(
                        ['&Prime;', '«', '»', '“', '”', '″', '′', '&quot;'],
                        '"',
                        html_entity_decode($col_content)
                    );
                    $shortcode_clean = preg_replace('/\s+/u', ' ', $shortcode_clean);

                    if (preg_match('/type\s*=\s*"([^"]+)"/i', $shortcode_clean, $typeMatch) &&
                        strpos(strtolower($typeMatch[1]), 'nivo') !== false
                    ) {
                        if (preg_match('/images\s*=\s*"([^"]+)"/i', $shortcode_clean, $imgMatch) ||
                            preg_match('/images\s*=\s*([^\s\]]+)/i', $shortcode_clean, $imgMatch)
                        ) {
                            $image_ids_str = trim($imgMatch[1], ' "');
                            $image_ids = array_filter(array_map('trim', explode(',', $image_ids_str)));

                            $nivo_urls = [];
                            foreach ($image_ids as $image_id) {
                                $img_response = wp_remote_get("https://digithome.be/wp-json/wp/v2/media/{$image_id}");
                                if (!is_wp_error($img_response)) {
                                    $img_body = wp_remote_retrieve_body($img_response);
                                    $img_data = json_decode($img_body, true);
                                    if (!empty($img_data['source_url'])) {
                                        $nivo_urls[] = esc_url($img_data['source_url']);
                                    }
                                }
                            }

                            if (!empty($nivo_urls)) {
                                $cols['nivo-gallery-slider'] = $nivo_urls; // assign here directly
                            }
                        }
                    }
                    continue;
                }

                // Remove <h2 class="ruban">…</h2>
                $col_content = preg_replace('/<h2 class="ruban">.*?<\/h2>/s', '', $col_content);
                $col_content = trim($col_content);

                // Skip column if now empty
                if ($col_content === '' || $col_content === '&nbsp;') {
                    continue;
                }

                // 🔹 Handle blockquote reviews
                if (stripos($col_content, '<blockquote') !== false) {
                    $review_item = [
                        'review-title'      => '',
                        'review-content'    => '',
                        'review-image'      => ''
                    ];

                    if (preg_match('/<blockquote[^>]*cite="([^"]+)"[^>]*>(.*?)<\/blockquote>/s', $col_content, $bqMatch)) {
                        $review_item['review-title'] = trim(html_entity_decode($bqMatch[1]));
                        if (preg_match_all('/<p>(.*?)<\/p>/s', $bqMatch[2], $p_matches)) {
                            $review_item['review-content'] = implode("\n\n", array_map('trim', array_map('html_entity_decode', $p_matches[1])));
                        }
                    }

                    // Extract image
                    if (preg_match('/\[vc_single_image[^\]]*\]/i', $col_content, $imgMatch)) {
                        if (preg_match('/image\s*=\s*[\'"]?(\d+)[\'"]?/u', $imgMatch[0], $m)) {
                            $image_id = $m[1];
                            $img_response = wp_remote_get("https://digithome.be/wp-json/wp/v2/media/{$image_id}");
                            if (!is_wp_error($img_response)) {
                                $img_body = wp_remote_retrieve_body($img_response);
                                $img_data = json_decode($img_body, true);
                                if (!empty($img_data['source_url'])) {
                                    $review_item['review-image'] = $img_data['source_url'];
                                }
                            }
                        }
                    }

                    // ✅ Append instead of overwrite
                    $cols['slider-main-title'] = $last_review_main_title;
                    $cols['slider'][] = $review_item;
                    continue;
                }


                // 🔹 Handle vc_column_text
                // Track if we already handled the first "Texte" block
                $first_texte_done = false;

                if (stripos($col_content, '[vc_column_text') !== false) {
                    $col_content = preg_replace('/\[\/?vc_column_text[^\]]*\]/', '', $col_content);
                    $col_content = preg_replace('/\[vc_empty_space[^\]]*\]/', '', $col_content);
                    $col_content = trim($col_content);

                    // Skip blank vc_column_text
                    if ($col_content !== '' && $col_content !== '&nbsp;') {
                        $images_in_text = [];
                        if (preg_match_all('/\[vc_single_image[^\]]*\]/i', $col_content, $imgMatches)) {
                            foreach ($imgMatches[0] as $img_shortcode) {
                                $image_url = '';
                                if (preg_match('/image\s*=\s*[\'"]?(\d+)[\'"]?/u', $img_shortcode, $m)) {
                                    $image_id = $m[1];
                                    $img_response = wp_remote_get("https://digithome.be/wp-json/wp/v2/media/{$image_id}");
                                    if (!is_wp_error($img_response)) {
                                        $img_body = wp_remote_retrieve_body($img_response);
                                        $img_data = json_decode($img_body, true);
                                        if (!empty($img_data['source_url'])) {
                                            $image_url = esc_url($img_data['source_url']);
                                        }
                                    }
                                }

                                if ($image_url) {
                                    $images_in_text[] = $image_url;
                                }

                                // Remove shortcode placeholder
                                $col_content = str_replace($img_shortcode, '', $col_content);
                            }
                        }
                    }

                    // Detect type
                    if (preg_match('/<h2[^>]*>.*?<\/h2>\s*<ul[^>]*>.*?<li>.*?<\/li>.*?<\/ul>/s', $col_content)) {
                        $key = 'Liste';
                    } elseif (preg_match('/<h2[^>]*class="titrenoir"[^>]*>.*?<\/h2>/s', $col_content)) {
                        $key = 'Séparateur';
                    } elseif (preg_match('/<h2[^>]*class="titrerouge centre"[^>]*>.*?<\/h2>/s', $col_content)) {
                        $key = 'Texte';
                    } else {
                        $key = 'single_column_text';
                    }

                    // ✅ Handle first vs later Texte blocks
                    if ($key === 'Texte' && !$first_texte_done) {
                        // First Texte block
                        $cols['Texte'] = $col_content;
                        if (!empty($images_in_text)) {
                            $cols['Images'] = [ $images_in_text[0] ]; // Only first image
                            // Reinsert any extra images back into text
                            if (count($images_in_text) > 1) {
                                foreach (array_slice($images_in_text, 1) as $extra_img) {
                                    $cols['Texte'] .= '<img src="' . esc_url($extra_img) . '" alt="">';
                                }
                            }
                        }
                        $first_texte_done = true; // Mark first handled
                    } else {
                        // Later Texte blocks OR non-Texte blocks → keep everything inline
                        if (!empty($images_in_text)) {
                            foreach ($images_in_text as $img_url) {
                                $col_content .= '<img src="' . esc_url($img_url) . '" alt="">';
                            }
                        }
                        $cols[$key] = $col_content;
                    }

                    continue;
                }

                // 🔹 Handle vc_single_image
                if (stripos($col_content, '[vc_single_image') !== false) {
                    $key = 'single_column_image';
                    if (preg_match('/image\s*=\s*[\'"]?(\d+)[\'"]?/u', $col_content, $m)) {
                        $image_id = $m[1];
                        $img_response = wp_remote_get("https://digithome.be/wp-json/wp/v2/media/{$image_id}");
                        if (!is_wp_error($img_response)) {
                            $img_body = wp_remote_retrieve_body($img_response);
                            $img_data = json_decode($img_body, true);
                            if (!empty($img_data['source_url'])) {
                                $cols[$key] = $img_data['source_url'];
                            }
                        }
                    }
                    continue;
                }

                // 🔹 Handle vc_video
                if (stripos($col_content, '[vc_video') !== false) {
                    $key = 'oembed_youtube_link';
                    if (preg_match('/link=\s*[\'"]?([^\'"\]]+)[\'"]?/u', $col_content, $m)) {
                        $video_url = trim($m[1]);

                        // Convert youtu.be short link to full YouTube URL
                        if (preg_match('#https?://youtu\.be/([a-zA-Z0-9_-]+)#', $video_url, $vidMatch)) {
                            $video_url = 'https://www.youtube.com/watch?v=' . $vidMatch[1];
                        }

                        $cols[$key] = $video_url;
                    }
                    continue;
                }


                // Default
                $cols['raw_content'] = $col_content;
            }

            // Remove empty single_column_text early
            if (isset($cols['single_column_text']) && trim(strip_tags($cols['single_column_text'])) === '') {
                unset($cols['single_column_text']);
            }

            // Group text + image
            if (isset($cols['single_column_text']) && isset($cols['single_column_image'])) {
                $cols = [
                    'contenu_et_image' => [
                        'single_column_text'  => $cols['single_column_text'],
                        'single_column_image' => $cols['single_column_image'],
                    ]
                ];
            }

            // ✅ Only create Texte if it's not empty after trimming tags & spaces
            if (isset($cols['single_column_text']) && trim(strip_tags($cols['single_column_text'])) !== '') {
                $decoded_text = html_entity_decode($cols['single_column_text'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $decoded_text = preg_replace('/\s+/', ' ', $decoded_text);
                $decoded_text = trim($decoded_text);

                $cols = [
                    'Texte' => $decoded_text,
                ];
            }


            if (preg_match('/<h2[^>]*class="titrerouge[^"]*"[^>]*>(.*?)<\/h2>\s*<ul[^>]*class="complement"[^>]*>(.*?)<\/ul>/s', $col_content, $secMatch)) {
                $section_title = trim(strip_tags($secMatch[1])); // e.g. "Téléchargements"
                $ul_html       = $secMatch[2]; // the actual <ul> content

                $downloads = [];
                if (preg_match_all('/<li>(.*?)<\/li>/s', $ul_html, $liMatches)) {
                    foreach ($liMatches[1] as $li) {
                        $item = [
                            'url'   => '',
                            'icon'  => '',
                            'label' => '',
                            'title' => '',
                        ];

                        // Case: <a href="..."> inside <li>
                        if (preg_match('/<a[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/s', $li, $aMatch)) {
                            $item['url'] = trim($aMatch[1]);
                            $inner       = $aMatch[2];

                            if (preg_match('/<i[^>]*class="([^"]+)"/', $inner, $iconMatch)) {
                                $item['icon'] = $iconMatch[1];
                            }
                            if (preg_match('/<span[^>]*class="df"[^>]*>(.*?)<\/span>/', $inner, $dfMatch)) {
                                $item['label'] = trim($dfMatch[1]);
                            }
                            if (preg_match('/<span[^>]*class="dfn"[^>]*>(.*?)<\/span>/', $inner, $dfnMatch)) {
                                $item['title'] = trim($dfnMatch[1]);
                            }
                        } else {
                            // Case: no <a> (firmware only)
                            if (preg_match('/<span[^>]*class="dfn"[^>]*>(.*?)<\/span>/', $li, $dfnMatch)) {
                                $item['title'] = trim($dfnMatch[1]);
                            }
                            if (preg_match('/<i[^>]*class="([^"]+)"/', $li, $iconMatch)) {
                                $item['icon'] = $iconMatch[1];
                            }
                            if (preg_match('/<span[^>]*class="df"[^>]*>(.*?)<\/span>/', $li, $dfMatch)) {
                                $item['label'] = trim($dfMatch[1]);
                            }
                        }

                        $downloads[] = $item;
                    }
                }

                if (!empty($downloads)) {
                    $cols[] = [
                        'section_title' => $section_title,
                        'downloads'     => $downloads,
                    ];
                }
            }



            if (!empty($cols)) {
                $structured_data[] = $cols;
            }
        }
    }
}




/*Second Tab Data */

$html = $data['meta']['caracteristiques_techniques_contenu'] ?? '';

$extra_details = [];
if (!empty($html)) {
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);

    foreach ($xpath->query('//h2') as $h2) {
        $main_title = trim($h2->textContent);
        $section    = [
            'main_title' => $main_title,
            'details'    => []
        ];

        // Find the table right after <h2>
        $table = $xpath->query('following-sibling::table[1]', $h2)->item(0);
        if ($table) {
            foreach ($xpath->query('.//tr', $table) as $tr) {
                $tds = $xpath->query('.//td', $tr);

                if ($tds->length === 2) {
                    $title = trim($tds->item(0)->textContent);

                    // ✅ Handle lists inside TD
                    $second_td = $tds->item(1);
                    $list_items = [];
                    foreach ($xpath->query('.//li', $second_td) as $li) {
                        $list_items[] = trim($li->textContent);
                    }

                    if (!empty($list_items)) {
                        // store as array of values
                        $description = implode(', ', $list_items);
                    } else {
                        $description = trim($second_td->textContent);
                    }

                    $section['details'][] = [
                        'title'       => rtrim($title, ':'),
                        'description' => $description
                    ];
                } elseif ($tds->length === 1) {
                    $section['details'][] = [
                        'title'       => '',
                        'description' => trim($tds->item(0)->textContent)
                    ];
                }
            }
        }

        $extra_details[] = $section;
    }
}

// Add to structure
$structured['caracteristiques_techniques_contenu'] = $extra_details;


/*Second Tab Data End */


// Initialize flexible content arrays
$flex_texts = [];
$flex_Liste = [];
$flex_list_title = '';
$flex_video_url = '';
$flex_content_blocks = []; // multiple contenu_et_image
$flex_sliders = [];
$flex_text_blocks = [];

$flexible_data = [];
$last_index = count($structured_data) - 1;
foreach ($structured_data as $i => $data) {
    // Texte
    if (!empty($data['Texte'])) {
        $flexible_data[] = [
            'acf_fc_layout' => 'texte',
            'texte'         => $data['Texte'],
        ];     
    }

     // Images
    if (!empty($data['Images']) && is_array($data['Images'])) {
        foreach ($data['Images'] as $img_url) {
            $img_id = import_image_from_url($img_url, $product_id);

            $flexible_data[] = [
                'acf_fc_layout' => 'image',
                'image'         => $img_id,     // ACF Image field (ID)
                'image_url'     => $img_url,    // optional: keep URL if needed
            ];
        }
    }

    // Nivo gallery → repeater
        if (!empty($data['nivo-gallery-slider'])) {
        $attachment_ids = [];

        foreach ($data['nivo-gallery-slider'] as $url) {
            $id = attachment_url_to_postid($url);
            if (!$id) {
                $id = import_image_from_url($url, $post_id);
            }
            if ($id) {
                $attachment_ids[] = $id;
            }
        }

        if (!empty($attachment_ids)) {
            $flexible_data[] = [
                'acf_fc_layout' => 'product_gallery',
                'product_gallery_images'  => $attachment_ids,
            ];
        }
    }



    /**
     * ✅ Add to flexible layout if bloc_texts has content
     */
    if (!empty($data['Séparateur'])) {
        $flexible_data[] = [
            'acf_fc_layout' => 'bloc_marques',
            'texte'         => $data['Séparateur'], // merge all term textes
        ];
    }


    
  // Liste
    if (!empty($data['Liste'])) {
        $list_html = $data['Liste'];

        // ✅ Skip the list entirely if <h2> has class "titrerouge center down"
        if (!preg_match('/<h2[^>]*class=[\'"][^\'"]*titrerouge center down[^\'"]*[\'"][^>]*>/i', $list_html)) {

            $list_title = '';
            $list_items = [];

            // Extract title if present
            if (preg_match('/<h2[^>]*class=[\'"][^\'"]*titrerouge[^\'"]*[\'"][^>]*>(.*?)<\/h2>/is', $list_html, $m)) {
                $list_title = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $list_html = str_replace($m[0], '', $list_html);
            }

            // Extract <li> items
            if (preg_match_all('/<li[^>]*>(.*?)<\/li>/is', $list_html, $matches)) {
                foreach ($matches[1] as $line) {
                    $line = trim(html_entity_decode(strip_tags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($line !== '') {
                        $list_items[] = ['texte' => $line];
                    }
                }
            }

            // Only add to flexible content if we have list items
            if (!empty($list_items)) {
                $flexible_data[] = [
                    'acf_fc_layout'  => 'liste',
                    'liste_titre'    => $list_title,
                    'liste_repeater' => $list_items,
                ];
            }
        }
    }


    
   // Video
    if (!empty($data['oembed_youtube_link'])) {
        $video_url = trim($data['oembed_youtube_link']);
        $flexible_data[] = [
            'acf_fc_layout' => 'oembed_youtube_link',
            'video'         => $video_url,
        ];     
    }


    // Contenu + image
    if (!empty($data['contenu_et_image'])) {
        $block = $data['contenu_et_image'];
        $img_id = !empty($block['single_column_image'])
        ? import_image_from_url($block['single_column_image'], $product_id)
        : '';

        $flexible_data[] = [
            'acf_fc_layout' => 'contenu_et_image',
            'contenu_texte' => $block['single_column_text'] ?? '',
            'contenu_image' => $img_id,
        ];      
    }


    //ACF repeater multiple_images gallery
    if (!empty($data['multiple_images_combined']) && is_array($data['multiple_images_combined'])) {
        $gallery_rows = [];

        foreach ($data['multiple_images_combined'] as $img_url) {
            $img_id = import_image_from_url($img_url, $product_id);
            if ($img_id) {
                $gallery_rows[] = [
                    'image' => $img_id, // subfield key inside repeater
                ];
            }
        }

        if (!empty($gallery_rows)) {
            $flexible_data[] = [
                'acf_fc_layout' => 'multiple_images', // layout name
                'images'        => $gallery_rows,     // repeater field key
            ];
        }
    }

    /*MP4 video layout start*/
         if (!empty($data['video_url'])) {
            $flexible_data[] = [
                'acf_fc_layout' => 'texte',
                'texte'         => $data['video_url'],
            ];     
        }
    /*MP4 video layout end*/

    // Slider
    if (!empty($data['slider'])) {
        $slider_blocks = [];
        foreach ($data['slider'] as $s) {
            $img_id = !empty($s['review-image'])
            ? import_image_from_url($s['review-image'], $product_id)
            : '';

            $slider_blocks[] = [
                'slider_image' => $img_id,
                'slider_texte' => $s['review-content'] ?? '',
                'slider_lien'  => [
                    'url'    => '#',
                    'title'  => $s['review-title'] ?? '',
                    'target' => '_blank'
                ]
            ];         
        }

        $flexible_data[] = [
            'acf_fc_layout' => 'slider',
            'slider_titre'  => $data['slider-main-title'] ?? '',
            'sliders'       => $slider_blocks
        ];
    }

     // ✅ Add separator only if NOT last iteration
    if ($i !== $last_index) {
        $flexible_data[] = [
            'acf_fc_layout' => 'separateur',
        ];
    }
}

// Texte field
$flex_text_value = implode("\n", $flex_texts);

// Liste repeater
$flex_text_Liste = array_map(fn($li) => ['texte' => $li], $flex_Liste);

// --- IMPORT / UPDATE PRODUCT ---
        $existing_product_id = $post_id;
    
        
        $post = get_post($existing_product_id);
        $product_id = 0;

        if ($post && $post->post_type === 'product') {
            $product_id = $existing_product_id;
            wp_update_post([
                'ID'           => $product_id,
                //'post_content' => 'Imported via sample.php',
                'post_status'  => 'publish',
                'post_type'    => 'product',
            ]);
        } else {
            $product_id = wp_insert_post([
               // 'post_content' => 'Imported via sample.php',
                'post_status'  => 'publish',
                'post_type'    => 'product',
        ]);}



// --- FLEXIBLE CONTENT DATA ---
//$flexible_data = [];

    // Add Texte blocks
    foreach ($flex_text_blocks as $text) {
        $flexible_data[] = [
            'acf_fc_layout' => 'texte',
            'texte'         => $text['texte'],
        ];
    }

    // Liste block
    if (!empty($flex_text_Liste)) {
        $flexible_data[] = [
            'acf_fc_layout' => 'liste',
            'liste_titre'   => $flex_list_title,
            'liste_repeater'=> $flex_text_Liste,
        ];
    }


    // ✅ Add video block
    if (!empty($flex_video_url)) {
        $flexible_data[] = [
            'acf_fc_layout'      => 'oembed_youtube_link',
            'video'=> $flex_video_url,
        ];
    }

// Separateur, video, slider, multiple_images remain same as in your previous code
// Add all contenu_et_image blocks
// foreach ($flex_content_blocks as $block) {
//     $flex_content_img_id = import_image_from_url($block['contenu_image'], $product_id);
//     $flexible_data[] = [
//         'acf_fc_layout' => 'contenu_et_image',
//         'contenu_texte' => $block['contenu_texte'] ?? '',
//         'contenu_image' => $flex_content_img_id ?: '',
//     ];
// }


    $brand_array = [];
    foreach ($structured_data as $block) {
        if (!empty($block['Séparateur'])) {
            $brand_array['Séparateur'][] = trim($block['Séparateur']);
        }
    }

    $bloc_texts = []; // collect term textes here

    $marques_terms = wp_get_post_terms($product_id, 'marques');

    if (!empty($marques_terms) && !is_wp_error($marques_terms)) {
        foreach ($marques_terms as $term) {

            // Combine all "Séparateur" blocks
            $brand_content = !empty($brand_array['Séparateur'])
                ? implode('<br><br>', $brand_array['Séparateur'])
                : '';

            $marque_content   = !empty($marque_info['content']) ? $marque_info['content'] : '';

            // ✅ Update marque content (new field)
            if (!empty($marque_content)) {
                update_field('texte', $marque_content, 'marques_' . $term->term_id);
            }

            if (!empty($brand_content)) {
                // ✅ Update ACF text field
                update_field('texte_copier', $brand_content, 'marques_' . $term->term_id);

                // ✅ Get dynamic image URL from your array
                $image_url = !empty($marque_info['image']) ? $marque_info['image'] : '';

                if (!empty($image_url)) {

                    // Try to get attachment ID
                    $attachment_id = attachment_url_to_postid($image_url);

                    // Upload if not already in Media Library
                    if (!$attachment_id) {
                        $tmp = download_url($image_url);
                        if (!is_wp_error($tmp)) {
                            $file_array = [
                                'name' => basename($image_url),
                                'tmp_name' => $tmp,
                            ];

                            if (!function_exists('media_handle_sideload')) {
                                require_once ABSPATH . 'wp-admin/includes/image.php';
                                require_once ABSPATH . 'wp-admin/includes/file.php';
                                require_once ABSPATH . 'wp-admin/includes/media.php';
                            }

                            $attachment_id = media_handle_sideload($file_array, 0);

                            if (is_wp_error($attachment_id)) {
                                @unlink($tmp);
                                $attachment_id = 0;
                            }
                        }
                    }

                    // ✅ Update ACF image field dynamically
                    if ($attachment_id && !is_wp_error($attachment_id)) {
                        update_field('image', $attachment_id, 'marques_' . $term->term_id);
                    } else {
                        // fallback (if your ACF field stores URL instead of ID)
                        update_field('image', $image_url, 'marques_' . $term->term_id);
                    }
                }

                // ✅ Collect for flexible content
                $bloc_texts[] = $brand_content;
            }
        }
    }


// ✅ Add multiple sliders
if (!empty($flex_sliders)) {
    $slider_blocks = [];
    foreach ($flex_sliders as $slider) {
        $review_img_id = !empty($slider['review-image']) 
        ? import_image_from_url($slider['review-image'], $product_id) 
        : '';

        $slider_blocks[] = [
            'slider_image' => $review_img_id,
            'slider_texte' => $slider['review-content'],
            'slider_lien'  => [
                'url'    => '#',
                'title'  => $slider['review-title'],
                'target' => '_blank'
            ]
        ];
    }

    $flexible_data[] = [
        'acf_fc_layout' => 'slider',
        'slider_titre'  => $flex_sliders[0]['review-main-title'] ?? '',
        'sliders'       => $slider_blocks
    ];
}

/*Download PDF*/
foreach ($structured_data as $data_block) {

    if (!empty($data_block[0]['downloads']) && !empty($data_block[0]['section_title'])) {

        $download_html = '<h2>' . esc_html($data_block[0]['section_title']) . '</h2><ul style="list-style:none; padding-left:0;">';

        foreach ($data_block[0]['downloads'] as $dl) {
            $label = trim($dl['label'] ?? '');
            $title = trim($dl['title'] ?? '');
            $url   = $dl['url'] ?? '';

            $download_html .= '<li style="margin-bottom:1em;">'; // space between items

            if ($url) {
                $download_html .= '<a href="' . esc_url($url) . '" target="_blank" style="text-decoration:none; color:inherit;">';
            }

            if ($label !== '') {
                $download_html .= esc_html($label);
            }

            if ($title !== '') {
                $download_html .= '<div>' . esc_html($title) . '</div>';
            }

            if ($url) {
                $download_html .= '</a>';
            }

            $download_html .= '</li>';
        }

        $download_html .= '</ul>';

        $flexible_data[] = [
            'acf_fc_layout' => 'texte',
            'texte'         => $download_html,
        ];
    }
}


// ✅ Second tab Static "caracteristiques" block for your ACF flexible content
// Define multiple "caracteristiques" blocks
$extra_details = $structured['caracteristiques_techniques_contenu'];

// ✅ Initialize flexible data
$flexible_data_second_tab = [];

if (!empty($extra_details) && is_array($extra_details)) {
    foreach ($extra_details as $section) {
        $title_gauche = $section['main_title'] ?? '';
        $repeater = [];

        if (!empty($section['details']) && is_array($section['details'])) {
            foreach ($section['details'] as $detail) {
                $left  = trim($detail['title'] ?? '');
                $right = trim($detail['description'] ?? '');

                // ✅ If left is empty → move right into left, clear right
                if (empty($left) && !empty($right)) {
                    $left  = $right;
                    $right = '';
                }

                $repeater[] = [
                    'texte_de_gauche' => $left,
                    'texte_de_droite' => $right,
                ];
            }
        }

        $flexible_data_second_tab[] = [
            'acf_fc_layout' => 'caracteristiques',
            'title_gauche'  => $title_gauche,
            'gauche_droite_repeater' => $repeater,
        ];
    }
}

// ✅ Save to ACF flexible content field
update_field('field_68b02d9377f10', $flexible_data_second_tab, $product_id);
// Example: add other blocks like slider, video, multiple_images, separateur here...

update_field('field_68ac202c4e48e',$flexible_data, $product_id);

echo "✅ Product Imported/Updated with all flexible layouts (multiple contenu_et_image supported).";

$new_status = 1;       // new value for insert_status

$wpdb->update(
    $table_name,
    [ 'acf_status' => $new_status ],   // columns to update
    [ 'id' => $id ],                      // WHERE condition
    [ '%d' ],                             // format for update values
    [ '%d' ]                              // format for where condition
);

}