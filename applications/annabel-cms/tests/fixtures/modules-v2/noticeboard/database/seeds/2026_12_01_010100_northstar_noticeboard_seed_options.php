<?php

declare(strict_types=1);

use Codemonster\Database\Seeders\Seeder;

return new class () extends Seeder {
    public function run(): void
    {
        if (!db()->table('m_northstar_noticeboard_options')->where('id', 1)->exists()) {
            db()->table('m_northstar_noticeboard_options')->insert([
                'id' => 1, 'revision' => 1, 'enabled' => 0, 'heading' => '',
                'message' => '', 'tone' => 'information', 'contact_extension' => 0,
            ]);
        }
    }
};
