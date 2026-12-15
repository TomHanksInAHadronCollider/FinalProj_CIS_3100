<?php
declare(strict_types=1);

/**
 * Service catalog: what each service accepts, how it prompts Gemini, and the
 * JSON schema its answer must follow (enforced by Gemini structured output).
 *
 *  - Core media services ("media-insights"): visual tagging for images,
 *    summaries for PDFs, transcripts for audio.
 *  - ListingLens for Real Estate (extra credit): a themed, priced product
 *    line on the same pipeline.
 */
final class Catalog
{
    private static function s(): array { return ['type' => 'STRING']; }
    private static function int(): array { return ['type' => 'INTEGER']; }
    private static function bool(): array { return ['type' => 'BOOLEAN']; }
    private static function arr(array $items): array { return ['type' => 'ARRAY', 'items' => $items]; }
    private static function enum(string ...$values): array { return ['type' => 'STRING', 'enum' => $values]; }
    private static function obj(array $props): array
    {
        return ['type' => 'OBJECT', 'properties' => $props, 'required' => array_keys($props)];
    }

    private static function base(): array
    {
        return ['title' => self::s(), 'summary' => self::s(), 'tags' => self::arr(self::s())];
    }

    private const FAIR_HOUSING = 'Follow US Fair Housing Act advertising rules: describe the property, never the people. '
        . 'Do not mention or imply race, color, religion, sex, disability, familial status or national origin '
        . "(avoid phrases like 'perfect for families', 'walking distance to church', 'exclusive neighborhood'). "
        . 'If anything in your draft could violate this, rewrite it and report it in fair_housing_check.';

    public const SERVICES = [
        'media-insights' => [
            'name' => 'Media Insights',
            'family' => 'Core media services',
            'kinds' => ['image', 'pdf', 'audio'],
            'tagline' => 'Visual tagging for images, summaries for PDFs, transcripts for audio.',
            'unit_price_usd' => 0.02,
        ],
        'listing-copywriter' => [
            'name' => 'Listing Copywriter',
            'family' => 'ListingLens for Real Estate',
            'kinds' => ['image'],
            'tagline' => 'Turn a property photo into a Fair-Housing-checked headline, MLS paragraph, alt text and hashtags.',
            'unit_price_usd' => 0.15,
        ],
        'photo-qa' => [
            'name' => 'Listing Photo QA',
            'family' => 'ListingLens for Real Estate',
            'kinds' => ['image'],
            'tagline' => 'Score listing photos, flag lighting/tilt/clutter problems and privacy risks, and pick the hero shot.',
            'unit_price_usd' => 0.10,
        ],
        'disclosure-digest' => [
            'name' => 'Disclosure & Inspection Digest',
            'family' => 'ListingLens for Real Estate',
            'kinds' => ['pdf'],
            'tagline' => 'Inspection reports and disclosures become a severity-ranked issue list plus questions for the seller.',
            'unit_price_usd' => 0.75,
        ],
        'showing-notes' => [
            'name' => 'Showing Notes',
            'family' => 'ListingLens for Real Estate',
            'kinds' => ['audio'],
            'tagline' => 'Voice memos from showings become transcripts, buyer interest scores and follow-up tasks.',
            'unit_price_usd' => 0.25,
        ],
    ];

    public const PLANS = [
        ['id' => 'starter', 'name' => 'Starter', 'price_usd_month' => 0,
            'includes' => '25 assets/month, Media Insights only, semantic search'],
        ['id' => 'agent-pro', 'name' => 'Agent Pro', 'price_usd_month' => 29,
            'includes' => '300 assets/month, all ListingLens services, cross-modal photo search, JSON export'],
        ['id' => 'brokerage', 'name' => 'Brokerage', 'price_usd_month' => 249,
            'includes' => '5,000 assets/month across up to 25 agents, priority processing, usage reporting'],
    ];

    public static function accepts(string $service, ?string $kind): bool
    {
        return $kind !== null && isset(self::SERVICES[$service])
            && in_array($kind, self::SERVICES[$service]['kinds'], true);
    }

    /** @return array{prompt: string, schema: array} */
    public static function task(string $service, string $kind): array
    {
        $b = self::base();
        $tasks = [
            'media-insights' => [
                'image' => [
                    'prompt' => 'You are a digital-asset librarian. Analyze this image for a searchable media library. '
                        . 'Give a short title, a 2-3 sentence summary, 5-12 lowercase search tags, the main objects, '
                        . 'the scene type, up to 5 dominant colors as common color names, accessible alt text '
                        . '(under 125 characters), and whether it is safe for work.',
                    'schema' => self::obj($b + [
                        'objects' => self::arr(self::s()), 'scene' => self::s(),
                        'dominant_colors' => self::arr(self::s()), 'alt_text' => self::s(),
                        'safe_for_work' => self::bool(),
                    ]),
                ],
                'pdf' => [
                    'prompt' => 'You are a document analyst. Read this PDF and produce: a short title, an executive '
                        . 'summary of 3-5 sentences, 5-12 lowercase search tags, 3-7 key points, the document type '
                        . '(e.g. invoice, contract, report, syllabus), and the named entities (people, organizations, places).',
                    'schema' => self::obj($b + [
                        'key_points' => self::arr(self::s()), 'document_type' => self::s(),
                        'entities' => self::arr(self::s()),
                    ]),
                ],
                'audio' => [
                    'prompt' => 'You are a transcription service. Transcribe this audio verbatim, then give a short '
                        . 'title, a 2-4 sentence summary, 5-12 lowercase search tags, the overall sentiment, the spoken '
                        . 'language as an ISO 639-1 code, the estimated number of speakers, and any action items mentioned.',
                    'schema' => self::obj($b + [
                        'transcript' => self::s(),
                        'sentiment' => self::enum('POSITIVE', 'NEUTRAL', 'NEGATIVE', 'MIXED'),
                        'language' => self::s(), 'speaker_count' => self::int(),
                        'action_items' => self::arr(self::s()),
                    ]),
                ],
            ],
            'listing-copywriter' => [
                'image' => [
                    'prompt' => 'You are an MLS listing copywriter. From this property photo write: a short title, a '
                        . 'one-line summary, 5-12 lowercase search tags, the room or area shown, a punchy headline (under '
                        . '70 characters), a 90-150 word listing paragraph describing only what is visible, a list of '
                        . 'selling features, ADA-friendly alt text, and 3-6 social hashtags. ' . self::FAIR_HOUSING,
                    'schema' => self::obj($b + [
                        'room_type' => self::s(), 'headline' => self::s(), 'listing_description' => self::s(),
                        'features' => self::arr(self::s()), 'alt_text' => self::s(),
                        'hashtags' => self::arr(self::s()),
                        'fair_housing_check' => self::obj(['passed' => self::bool(), 'notes' => self::s()]),
                    ]),
                ],
            ],
            'photo-qa' => [
                'image' => [
                    'prompt' => 'You are a real-estate photo editor reviewing a listing photo before it goes live. Give '
                        . 'a short title, a one-line summary, 5-12 lowercase search tags, a quality score from 1 to 10, '
                        . 'concrete issues (lighting, tilt/verticals, clutter, reflections, blur, low resolution), '
                        . 'recommended edits, privacy flags (people, faces, license plates, house numbers, personal '
                        . 'documents, family photos), and whether it would work as the hero (cover) shot.',
                    'schema' => self::obj($b + [
                        'quality_score' => self::int(), 'issues' => self::arr(self::s()),
                        'recommended_edits' => self::arr(self::s()), 'privacy_flags' => self::arr(self::s()),
                        'hero_shot_candidate' => self::bool(),
                    ]),
                ],
            ],
            'disclosure-digest' => [
                'pdf' => [
                    'prompt' => "You are assisting a buyer's agent. Read this inspection report or seller disclosure "
                        . 'and give a short title, a 3-5 sentence plain-English summary, 5-12 lowercase search tags, the '
                        . "property address if stated (otherwise 'not stated'), every material issue with its category "
                        . '(structural, roof, electrical, plumbing, HVAC, water/moisture, pest, safety, legal, other), '
                        . 'severity (LOW, MEDIUM or HIGH) and a recommendation, questions the buyer should ask the '
                        . "seller, and an overall risk rating. You are not giving legal advice; say 'consult a licensed "
                        . "professional' in the recommendation of every HIGH severity item.",
                    'schema' => self::obj($b + [
                        'property_address' => self::s(),
                        'issues' => self::arr(self::obj([
                            'item' => self::s(), 'category' => self::s(),
                            'severity' => self::enum('LOW', 'MEDIUM', 'HIGH'), 'recommendation' => self::s(),
                        ])),
                        'questions_for_seller' => self::arr(self::s()),
                        'overall_risk' => self::enum('LOW', 'MEDIUM', 'HIGH'),
                    ]),
                ],
            ],
            'showing-notes' => [
                'audio' => [
                    'prompt' => "You are an agent's assistant. This is a voice memo or recording from a property "
                        . 'showing or open house. Transcribe it verbatim, then give a short title, a 2-4 sentence '
                        . 'summary, 5-12 lowercase search tags, overall buyer sentiment, a buyer interest score from 1 '
                        . 'to 10, objections raised, features the buyers liked, and concrete follow-up tasks for the agent.',
                    'schema' => self::obj($b + [
                        'transcript' => self::s(),
                        'buyer_sentiment' => self::enum('POSITIVE', 'NEUTRAL', 'NEGATIVE', 'MIXED'),
                        'interest_score' => self::int(), 'objections' => self::arr(self::s()),
                        'liked_features' => self::arr(self::s()), 'follow_up_tasks' => self::arr(self::s()),
                    ]),
                ],
            ],
        ];
        if (!isset($tasks[$service][$kind])) {
            throw new InvalidArgumentException("Service {$service} does not handle {$kind} files.");
        }
        return $tasks[$service][$kind];
    }
}
