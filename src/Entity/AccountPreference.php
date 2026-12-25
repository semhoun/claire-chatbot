<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'account_preference')]
#[ORM\Index(name: 'idx_preference_brain', columns: ['brain_avatar'])]
#[ORM\Index(name: 'idx_preference_workflow', columns: ['comfyui_workflow'])]
class AccountPreference
{
    use PreferenceFields {
        values as public getParams;
        replace as public setParams;
    }

    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne(inversedBy: 'preference')]
        #[ORM\JoinColumn(name: 'account_id', nullable: false, onDelete: 'CASCADE')]
        private User $account,
    ) {
    }
}
