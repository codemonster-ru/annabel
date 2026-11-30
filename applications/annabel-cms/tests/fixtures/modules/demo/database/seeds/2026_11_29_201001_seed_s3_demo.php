<?php

use Codemonster\Database\Seeders\Seeder;

return new class () extends Seeder {
    public function run(): void
    {
        if (!db()->table('s3_demo')->where('value', 'reference')->exists()) {
            db()->table('s3_demo')->insert(['value' => 'reference']);
        }
    }
};
