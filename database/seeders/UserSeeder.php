<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // 課題指定の開発・採点用アカウント。新規DBでは山田太郎を最初に作成する。
        foreach ([
            'yamada@example.com' => '山田太郎',
            'suzuki@example.com' => '鈴木花子',
            'tanaka@example.com' => '田中一郎',
            'sato@example.com' => '佐藤美咲',
            'takahashi@example.com' => '高橋健太',
        ] as $email => $name) {
            User::firstOrCreate(['email' => $email], [
                'name' => $name,
                'password' => Hash::make('password'),
            ]);
        }
    }
}
