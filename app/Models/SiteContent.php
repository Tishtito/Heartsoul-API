<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One section of the company website's content, edited by Super Admins.
 * The shape, limits and defaults are the contract in frontend/docs/website-api.md.
 */
class SiteContent extends Model
{
    public const KEYS = ['site', 'home', 'services', 'about', 'contact'];

    /** Fields holding a list of {title, body} items, per section. */
    private const ITEM_LISTS = [
        'home' => ['highlights' => 12],
        'services' => ['items' => 24],
        'about' => ['values' => 12],
    ];

    /** Placeholder copy until the client sends real content. Must match apps/web/src/content.ts. */
    public const DEFAULTS = [
        'site' => [
            'name' => 'Heart and Soul Studio',
            'tagline' => 'Take more chances, dance more dances.',
            'email' => 'info@theheartsoul.co.ke',
            'phone' => '+254 700 000 000',
            'location' => 'Nairobi, Kenya',
            'hours' => 'Monday to Friday, 8:00 am to 5:00 pm',
            'footer_text' => 'Lorem ipsum dolor sit amet, consectetur adipiscing elit.',
            'slide_seconds' => 6,
        ],
        'home' => [
            'hero_title' => 'Lorem ipsum dolor sit amet.',
            'hero_body' => 'Consectetur adipiscing elit, sed do eiusmod tempor incididunt ut labore et dolore magna aliqua. Ut enim ad minim veniam, quis nostrud exercitation.',
            'hero_primary_label' => 'Get in touch',
            'hero_secondary_label' => 'Our services',
            'intro_title' => 'Lorem ipsum dolor sit amet, consectetur.',
            'intro_body' => "Lorem ipsum dolor sit amet, consectetur adipiscing elit. Integer nec odio. Praesent libero. Sed cursus ante dapibus diam. Sed nisi.\n\nNulla quis sem at nibh elementum imperdiet. Duis sagittis ipsum. Praesent mauris. Fusce nec tellus sed augue semper porta.",
            'highlights_title' => 'Why lorem ipsum',
            'highlights' => [
                ['title' => 'Lorem ipsum', 'body' => 'Mauris massa. Vestibulum lacinia arcu eget nulla. Class aptent taciti sociosqu ad litora torquent.'],
                ['title' => 'Dolor sit amet', 'body' => 'Curabitur sodales ligula in libero. Sed dignissim lacinia nunc. Curabitur tortor pellentesque nibh.'],
                ['title' => 'Consectetur', 'body' => 'Aenean quam. In scelerisque sem at dolor. Maecenas mattis. Sed convallis tristique sem.'],
            ],
        ],
        'services' => [
            'title' => 'Our services',
            'intro' => 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. Proin ut ligula vel nunc egestas porttitor.',
            'items' => [
                ['title' => 'Lorem ipsum', 'body' => 'Morbi lectus risus, iaculis vel, suscipit quis, luctus non, massa. Fusce ac turpis quis ligula lacinia aliquet.'],
                ['title' => 'Dolor sit', 'body' => 'Mauris ipsum. Nulla metus metus, ullamcorper vel, tincidunt sed, euismod in, nibh. Quisque volutpat condimentum velit.'],
                ['title' => 'Amet consectetur', 'body' => 'Class aptent taciti sociosqu ad litora torquent per conubia nostra, per inceptos himenaeos. Nam nec ante.'],
                ['title' => 'Adipiscing elit', 'body' => 'Sed lacinia, urna non tincidunt mattis, tortor neque adipiscing diam, a cursus ipsum ante quis turpis.'],
                ['title' => 'Sed do eiusmod', 'body' => 'Nulla facilisi. Ut fringilla. Suspendisse potenti. Nunc feugiat mi a tellus consequat imperdiet.'],
                ['title' => 'Tempor incididunt', 'body' => 'Vestibulum sapien. Proin quam. Etiam ultrices. Suspendisse in justo eu magna luctus suscipit.'],
            ],
        ],
        'about' => [
            'title' => 'About us',
            'intro' => 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. Sed non risus. Suspendisse lectus tortor, dignissim sit amet.',
            'story_title' => 'Our story',
            'story_body' => "Lorem ipsum dolor sit amet, consectetur adipiscing elit. Cras elementum ultrices diam. Maecenas ligula massa, varius a, semper congue, euismod non, mi.\n\nProin porttitor, orci nec nonummy molestie, enim est eleifend mi, non fermentum diam nisl sit amet erat. Duis semper. Duis arcu massa, scelerisque vitae, consequat in, pretium a, enim.\n\nPellentesque congue. Ut in risus volutpat libero pharetra tempor. Cras vestibulum bibendum augue.",
            'values_title' => 'What we believe',
            'values' => [
                ['title' => 'Lorem', 'body' => 'Praesent egestas leo in pede. Praesent blandit odio eu enim. Pellentesque sed dui ut augue blandit sodales.'],
                ['title' => 'Ipsum', 'body' => 'Vestibulum ante ipsum primis in faucibus orci luctus et ultrices posuere cubilia curae.'],
                ['title' => 'Dolor', 'body' => 'Aliquam nibh. Mauris ac mauris sed pede pellentesque fermentum. Maecenas adipiscing ante non diam sodales hendrerit.'],
                ['title' => 'Sit amet', 'body' => 'Ut velit mauris, egestas sed, gravida nec, ornare ut, mi. Aenean ut orci vel massa suscipit pulvinar.'],
            ],
        ],
        'contact' => [
            'title' => 'Contact us',
            'intro' => 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. Every message goes straight to our office.',
            'subjects' => ['General enquiry', 'Lorem ipsum', 'Dolor sit amet', 'Something else'],
        ],
    ];

    protected $fillable = ['key', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    /** Validation rules for the whole section object sent to PUT /website/{key}. */
    public static function rules(string $key): array
    {
        $short = ['required', 'string', 'max:150'];
        $long = ['required', 'string', 'max:5000'];

        $rules = match ($key) {
            'site' => [
                'name' => $short,
                'tagline' => $short,
                'email' => ['required', 'string', 'email', 'max:150'],
                'phone' => $short,
                'location' => $short,
                'hours' => $short,
                'footer_text' => ['required', 'string', 'max:300'],
                'slide_seconds' => ['required', 'integer', 'between:3,30'],
            ],
            'home' => [
                'hero_title' => $short,
                'hero_body' => $long,
                'hero_primary_label' => $short,
                'hero_secondary_label' => $short,
                'intro_title' => $short,
                'intro_body' => $long,
                'highlights_title' => $short,
            ],
            'services' => [
                'title' => $short,
                'intro' => $long,
            ],
            'about' => [
                'title' => $short,
                'intro' => $long,
                'story_title' => $short,
                'story_body' => $long,
                'values_title' => $short,
            ],
            'contact' => [
                'title' => $short,
                'intro' => $long,
                'subjects' => ['present', 'array', 'min:1', 'max:10'],
                'subjects.*' => $short,
            ],
        };

        foreach (self::ITEM_LISTS[$key] ?? [] as $field => $max) {
            $rules[$field] = ['present', 'array', "max:{$max}"];
            $rules["{$field}.*.title"] = $short;
            $rules["{$field}.*.body"] = $long;
        }

        return $rules;
    }

    /** The section as the website sees it: stored values merged over the defaults, known fields only. */
    public static function section(string $key): array
    {
        $defaults = self::DEFAULTS[$key];
        $stored = static::where('key', $key)->value('data');
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $stored = is_array($stored) ? $stored : [];

        $section = [];
        foreach ($defaults as $field => $default) {
            $value = array_key_exists($field, $stored) ? $stored[$field] : $default;

            if (isset(self::ITEM_LISTS[$key][$field])) {
                $value = array_values(array_map(
                    fn ($item) => ['title' => (string) ($item['title'] ?? ''), 'body' => (string) ($item['body'] ?? '')],
                    array_filter(is_array($value) ? $value : [], 'is_array'),
                ));
            } elseif (is_array($default)) {
                $value = array_values(array_map('strval', is_array($value) ? $value : $default));
            } elseif (is_int($default)) {
                $value = (int) $value;
            } else {
                $value = (string) $value;
            }

            $section[$field] = $value;
        }

        return $section;
    }

    /** All five sections, keyed by section key. */
    public static function sections(): array
    {
        $sections = [];
        foreach (self::KEYS as $key) {
            $sections[$key] = static::section($key);
        }

        return $sections;
    }
}
