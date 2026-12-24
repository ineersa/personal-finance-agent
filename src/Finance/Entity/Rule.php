<?php

declare(strict_types=1);

namespace App\Finance\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/** A lasting fact in the owner's words, such as "ZORVEX is my rent". */
#[ORM\Entity]
class Rule extends FinanceRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(options: ['comment' => 'Primary key within this tenant database.'])]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 300, options: ['comment' => 'What the owner says is true about their money.'])]
        #[Assert\NotBlank]
        #[Assert\Length(max: 300)]
        public string $text,
        #[ORM\ManyToOne(targetEntity: Source::class)]
        #[ORM\JoinColumn(options: ['comment' => 'The account or card it is about; empty for all.'])]
        public ?Source $source = null,
    ) {
    }

    public function __toString(): string
    {
        return $this->text;
    }

    public function getId(): ?int
    {
        return $this->id;
    }
}
