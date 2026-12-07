<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notions chosen by the tutee when booking a tutor.
 */
final class Version20261201145639 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Notions picked in tutoring requests';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE tutoring_request_notion (tutoring_request_id INT NOT NULL, notion_id INT NOT NULL, PRIMARY KEY (tutoring_request_id, notion_id))');
        $this->addSql('CREATE INDEX IDX_6BF30731A8172219 ON tutoring_request_notion (tutoring_request_id)');
        $this->addSql('CREATE INDEX IDX_6BF3073115242AAB ON tutoring_request_notion (notion_id)');
        $this->addSql('ALTER TABLE tutoring_request_notion ADD CONSTRAINT FK_6BF30731A8172219 FOREIGN KEY (tutoring_request_id) REFERENCES tutoring_request (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE tutoring_request_notion ADD CONSTRAINT FK_6BF3073115242AAB FOREIGN KEY (notion_id) REFERENCES notion (id) ON DELETE RESTRICT NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tutoring_request_notion DROP CONSTRAINT FK_6BF30731A8172219');
        $this->addSql('ALTER TABLE tutoring_request_notion DROP CONSTRAINT FK_6BF3073115242AAB');
        $this->addSql('DROP TABLE tutoring_request_notion');
    }
}
