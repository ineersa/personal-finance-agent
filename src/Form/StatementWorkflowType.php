<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;

final class StatementWorkflowType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('retry', SubmitType::class)
            ->add('approve', SubmitType::class, ['label' => 'Approve all drafts']);
    }

    public static function tokenId(int $id): string
    {
        return 'statement-workflow-'.$id;
    }
}
