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
namespace MuckiTeamsPlugin\Core\Content\TeamsChannel;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

final class TeamsChannelEntity extends Entity
{
    use EntityIdTrait;

    protected string $name;

    /**
     * Encrypted value, never the plain URL.
     */
    protected string $webhookUrl;

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getWebhookUrl(): string
    {
        return $this->webhookUrl;
    }

    public function setWebhookUrl(string $webhookUrl): void
    {
        $this->webhookUrl = $webhookUrl;
    }

    /**
     * Value of DeliveryStatus, null before the first attempt.
     */
    protected ?string $lastDeliveryStatus = null;

    protected ?string $lastDeliveryReason = null;

    protected ?int $lastDeliveryHttpStatus = null;

    protected ?\DateTimeInterface $lastDeliveryAt = null;

    protected ?\DateTimeInterface $lastSuccessAt = null;

    public function getLastDeliveryStatus(): ?string
    {
        return $this->lastDeliveryStatus;
    }

    public function setLastDeliveryStatus(?string $lastDeliveryStatus): void
    {
        $this->lastDeliveryStatus = $lastDeliveryStatus;
    }

    public function getLastDeliveryReason(): ?string
    {
        return $this->lastDeliveryReason;
    }

    public function setLastDeliveryReason(?string $lastDeliveryReason): void
    {
        $this->lastDeliveryReason = $lastDeliveryReason;
    }

    public function getLastDeliveryHttpStatus(): ?int
    {
        return $this->lastDeliveryHttpStatus;
    }

    public function setLastDeliveryHttpStatus(?int $lastDeliveryHttpStatus): void
    {
        $this->lastDeliveryHttpStatus = $lastDeliveryHttpStatus;
    }

    public function getLastDeliveryAt(): ?\DateTimeInterface
    {
        return $this->lastDeliveryAt;
    }

    public function setLastDeliveryAt(?\DateTimeInterface $lastDeliveryAt): void
    {
        $this->lastDeliveryAt = $lastDeliveryAt;
    }

    public function getLastSuccessAt(): ?\DateTimeInterface
    {
        return $this->lastSuccessAt;
    }

    public function setLastSuccessAt(?\DateTimeInterface $lastSuccessAt): void
    {
        $this->lastSuccessAt = $lastSuccessAt;
    }
}
