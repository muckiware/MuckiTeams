<?php declare(strict_types=1);
/**
 * MuckiTeamsPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiTeams
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiTeamsPlugin\Message;

/**
 * Title and text of a Teams message, already cleaned and cut to the allowed length.
 */
final readonly class MessageText
{
    public function __construct(
        public string $title,
        public string $text
    )
    {}
}
