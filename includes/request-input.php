<?php
namespace PMCookieBanner;
if (!defined('ABSPATH')) { exit; }

final class RequestInput {
    public static function appearance($input) {
        if (!is_array($input)) return new \WP_Error('pmcb_appearance', I18n::admin('invalid_appearance_value', Plugin::instance()->settings()['language']));
        $clean=array();
        $fields=array('layout','preset','background','text','muted','primary','primary_text','secondary','secondary_text','border','focus','radius','width','padding','font_size','font','logo_url','logo_alt','logo_width','reopen_position','launcher_icon','launcher_icon_url','launcher_size','launcher_offset_x','launcher_offset_y','launcher_offset_x_mobile','launcher_offset_y_mobile');
        foreach ($fields as $field) {
            if (!isset($input[$field])) continue;
            if (!is_string($input[$field]) && !is_int($input[$field])) return new \WP_Error('pmcb_appearance', I18n::admin('invalid_appearance_value', Plugin::instance()->settings()['language']));
            $value=wp_unslash($input[$field]);
            if (in_array($field,array('radius','width','padding','font_size','logo_width','launcher_size','launcher_offset_x','launcher_offset_y','launcher_offset_x_mobile','launcher_offset_y_mobile'),true)) $clean[$field]=absint($value);
            elseif ($field==='logo_url' || $field==='launcher_icon_url') $clean[$field]=esc_url_raw($value,array('http','https'));
            elseif (in_array($field,array('layout','preset','font','reopen_position','launcher_icon'),true)) $clean[$field]=sanitize_key($value);
            elseif ($field==='logo_alt') $clean[$field]=sanitize_text_field($value);
            else {
                $color=sanitize_hex_color($value);
                if (!$color) return new \WP_Error('pmcb_hex', I18n::admin('color_hex_invalid', Plugin::instance()->settings()['language']));
                $clean[$field]=$color;
            }
        }
        return $clean;
    }
}
