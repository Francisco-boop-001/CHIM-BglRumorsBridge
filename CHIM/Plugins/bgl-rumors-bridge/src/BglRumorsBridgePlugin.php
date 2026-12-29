<?php

/**
 * Injects active Dynamic Oghma rumors into Background Life thought and conversation prompts
 * via CHIM 4's native RumorManager without patching /opt/chim core PHP.
 */
declare(strict_types=1);

namespace BglRumorsBridge;

use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\NarrativeText;
use Chim\Managers\OghmaManager\OghmaGameplayRules;
use Chim\Managers\OghmaManager\OghmaGameplaySettings;
use Chim\Managers\OghmaManager\OghmaManager;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\RumorManager\RumorManager;
use Throwable;

final class BglRumorsBridgePlugin implements PluginInterface
{
    private const SECTION_NAME = 'bgl_rumors';
    private const HEADING = 'Rumors and news you have heard recently:';
    private const FRAMING_LINE = 'Treat these as tavern talk and word of mouth you may believe, doubt, mock, or ignore as fits your character.';

    /** @var array<string, string> Fallback mapping for hold capitals whose interior locations omit hold_location_id. */
    private const HOLD_CAPITAL_TAGS = [
        'solitude' => 'haafingar',
        'morthal' => 'hjaalmarch',
        'dawnstar' => 'pale',
        'windhelm' => 'eastmarch',
        'riften' => 'rift',
        'markarth' => 'reach',
        'raven rock' => 'solstheim',
    ];

    /**
     * Registers the Background Life prompt section without touching the database.
     */
    public function register(PluginRegistrar $registrar): void
    {
        $context = $registrar->context();
        $registrar->promptSection(
            self::SECTION_NAME,
            fn (ContextSectionsPayload $payload): array => $this->buildLines($context, $payload),
            after: 'character',
            turnKinds: [TurnKind::BGL_THOUGHT, TurnKind::BGL_CONVERSATION],
        );
    }

    /**
     * Resolves an Oghma hold tag from a Location::placeOf() structure, falling back to town/parent capitals.
     *
     * @param array<string, mixed>|null $place
     */
    public static function holdTagFromPlace(?array $place): ?string
    {
        if (!is_array($place)) {
            return null;
        }

        $holdName = is_string($place['hold']['name'] ?? null) ? $place['hold']['name'] : null;
        $tag = self::normalizeHoldName($holdName);
        if ($tag !== null) {
            return $tag;
        }

        foreach (['town', 'parent'] as $key) {
            $name = is_string($place[$key]['name'] ?? null) ? $place[$key]['name'] : null;
            if ($name === null || trim($name) === '') {
                continue;
            }
            $tag = self::normalizeHoldName($name);
            if ($tag !== null) {
                return $tag;
            }
            $lower = mb_strtolower(trim($name), 'UTF-8');
            if (isset(self::HOLD_CAPITAL_TAGS[$lower])) {
                return self::HOLD_CAPITAL_TAGS[$lower];
            }
        }

        return null;
    }

    /**
     * Appends a current-hold tag to an NPC's comma-separated Oghma knowledge tags unless already present or denied.
     */
    public static function mergeKnowledgeTags(?string $existingTags, ?string $holdTag): ?string
    {
        $normalizedHold = $holdTag !== null ? mb_strtolower(trim($holdTag), 'UTF-8') : '';
        if ($normalizedHold === '') {
            return $existingTags;
        }

        $existing = $existingTags !== null ? trim($existingTags) : '';
        if ($existing === '') {
            return $normalizedHold;
        }

        foreach (explode(',', $existing) as $rawTag) {
            $tag = mb_strtolower(trim($rawTag), 'UTF-8');
            if ($tag === $normalizedHold || $tag === '!' . $normalizedHold) {
                return $existingTags;
            }
        }

        return $existing . ', ' . $normalizedHold;
    }

    /**
     * Formats up to $maxRumors unique rumor texts into compact prompt section lines.
     *
     * @param array<int, array<string, mixed>> $rumors Rows returned by RumorManager::rumorsFor().
     * @return list<string>
     */
    public static function formatRumorLines(array $rumors, int $maxRumors): array
    {
        if ($maxRumors <= 0) {
            return [];
        }

        $bullets = [];
        $seen = [];
        foreach ($rumors as $rumor) {
            if (!is_array($rumor) || !is_string($rumor['text'] ?? null)) {
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', $rumor['text']) ?? '');
            if ($text === '') {
                continue;
            }
            $key = mb_strtolower($text, 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $bullets[] = '- ' . $text;
            if (count($bullets) >= $maxRumors) {
                break;
            }
        }

        if ($bullets === []) {
            return [];
        }

        return [self::HEADING, ...$bullets, self::FRAMING_LINE];
    }

    /**
     * Builds the <bgl_rumors> lines for BGL_THOUGHT and BGL_CONVERSATION turns, or [] when disabled or empty.
     *
     * @return list<string>
     */
    private function buildLines(PluginContext $context, ContextSectionsPayload $payload): array
    {
        try {
            if (!(bool) $context->setting('enabled')) {
                return [];
            }

            $turnKind = $payload->turnKind();
            if ($turnKind === TurnKind::BGL_THOUGHT) {
                if (!(bool) $context->setting('include_in_bgl_thought')) {
                    return [];
                }
            } elseif ($turnKind === TurnKind::BGL_CONVERSATION) {
                if (!(bool) $context->setting('include_in_bgl_conversation')) {
                    return [];
                }
            } else {
                return [];
            }

            $characterId = $payload->npcCharacterId;
            if ($characterId === null || $characterId <= 0 || trim($payload->playthroughId) === '') {
                return [];
            }

            if (!class_exists(RumorManager::class)) {
                return [];
            }

            $knowledgeTags = class_exists(Npc::class)
                ? Npc::findByCharacterId($characterId)?->getOghmaKnowledgeTags()
                : null;

            if ((bool) $context->setting('include_current_hold_tag')) {
                $holdTag = $this->resolveCurrentHoldTag($payload->playthroughId, $characterId);
                $knowledgeTags = self::mergeKnowledgeTags($knowledgeTags, $holdTag);
            }

            $maxRumors = max(1, min(10, (int) $context->setting('max_rumors')));
            $rumors = $this->fetchRumors($characterId, $payload->gamets, $knowledgeTags);

            return self::formatRumorLines($rumors, $maxRumors);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Reads rumors via RumorManager, working around CHIM 4.0.2's OghmaGameplayDAO::readableFacts() bug
     * where NPCs without an own Oghma article ($about['topics'] === []) trigger an [''] exclusion list
     * that drops every rumor lacking subject_topic/killer_topic (including manual rumors).
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchRumors(int $characterId, int $gamets, ?string $knowledgeTags): array
    {
        try {
            if (
                class_exists(OghmaManager::class)
                && class_exists(OghmaGameplayDAO::class)
                && class_exists(ConfigManager::class)
                && class_exists(OghmaGameplaySettings::class)
            ) {
                $about = OghmaManager::readerOf($characterId, $knowledgeTags);
                if ($about['topics'] === []) {
                    $config = new ConfigManager();
                    if (
                        !OghmaGameplaySettings::reachesPrompts($config)
                        || !$config->isOn(ConfigManager::OGHMA_GAMEPLAY_NPC_LEARNS, $characterId)
                    ) {
                        return [];
                    }
                    $limit = (int) $config->getForCharacter(ConfigManager::OGHMA_GAMEPLAY_RUMORS_IN_PROMPT, $characterId);
                    if ($limit <= 0) {
                        return [];
                    }
                    $days = (int) $config->getForCharacter(ConfigManager::OGHMA_GAMEPLAY_RUMORS_MAX_AGE_DAYS, $characterId);
                    $facts = OghmaGameplayDAO::readableFacts($about['tags'], $gamets, $days, ['__no_self_topic__'], $limit);
                    $playerName = class_exists(PlayerName::class) ? PlayerName::forDisplay() : 'Player';
                    $placeholder = class_exists(OghmaGameplayRules::class) ? OghmaGameplayRules::PLAYER : '{{player}}';
                    $rumors = [];
                    foreach ($facts as $fact) {
                        $text = str_replace($placeholder, $playerName, (string) ($fact['text'] ?? ''));
                        $prefix = class_exists(NarrativeText::class)
                            ? ucfirst(NarrativeText::ago((int) ($fact['gamets'] ?? $gamets), $gamets)) . ': '
                            : '';
                        $rumors[] = ['text' => $prefix . $text, 'source' => 'oghma.gameplay'];
                    }

                    return $rumors;
                }
            }

            $rumors = (new RumorManager())->rumorsFor($characterId, $gamets, $knowledgeTags);

            return is_array($rumors) ? $rumors : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Looks up the NPC's latest recorded BGL location and maps it to an Oghma hold tag.
     */
    private function resolveCurrentHoldTag(string $playthroughId, int $characterId): ?string
    {
        if (!class_exists(BglPosition::class) || !class_exists(Location::class)) {
            return null;
        }

        try {
            $positions = BglPosition::findLatest($playthroughId, [$characterId]);
            $locationId = $positions[$characterId]['location_id'] ?? null;
            if (!is_int($locationId) || $locationId <= 0) {
                return null;
            }

            return self::holdTagFromPlace(Location::placeOf($locationId));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Converts a hold display name into an Oghma hold tag using CHIM's rules when loaded.
     */
    private static function normalizeHoldName(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        if (class_exists(OghmaGameplayRules::class)) {
            return OghmaGameplayRules::holdTag($name);
        }

        $clean = (string) preg_replace('/\s+hold$/u', '', mb_strtolower(trim($name), 'UTF-8'));
        $clean = (string) preg_replace('/^the\s+/u', '', $clean);

        return match ($clean) {
            'haafingar', 'hjaalmarch', 'pale', 'winterhold', 'eastmarch', 'rift', 'falkreath', 'reach', 'whiterun', 'solstheim' => $clean,
            default => null,
        };
    }
}
