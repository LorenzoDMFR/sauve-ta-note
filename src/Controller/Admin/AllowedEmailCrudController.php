<?php

namespace App\Controller\Admin;

use App\Entity\AllowedEmail;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;

final class AllowedEmailCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return AllowedEmail::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityLabelInSingular('Adresse autorisée')->setEntityLabelInPlural('Adresses autorisées')
            ->setDefaultSort(['email' => 'ASC'])
            ->setPageTitle(Crud::PAGE_INDEX, 'Liste de la classe');
    }

    public function configureFields(string $pageName): iterable
    {
        yield EmailField::new('email', 'Adresse');
        yield DateTimeField::new('createdAt', 'Ajoutée le')->hideOnForm()->setTimezone('Europe/Paris');
    }
}
