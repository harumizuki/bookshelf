<?php

namespace Database\Seeders;

use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BookSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::first() ?? throw new RuntimeException('書籍の登録者が見つかりません。');
        $genreIds = Genre::pluck('id', 'name');
        $books = [
            ['吾輩は猫である', '夏目漱石', '9784101010014', '1905-01-01', ['小説'], '名もない猫の目を通して、明治の知識人たちの日常を風刺する小説。'],
            ['人を動かす', 'D・カーネギー', '9784422100524', '1936-10-01', ['ビジネス', '自己啓発'], '相手の立場を理解し、信頼を築いて人に働きかける方法を事例から学ぶ。'],
            ['リーダブルコード', 'Dustin Boswell', '9784873115658', '2012-06-23', ['技術書'], '命名や条件分岐の整理を通じて、他の人にも読みやすいコードを書く方法を解説する。'],
            ['7つの習慣', 'スティーブン・R・コヴィー', '9784863940246', '2013-08-30', ['ビジネス', '自己啓発'], '主体的な行動から他者との協働まで、日々の選択を支える七つの習慣を紹介する。'],
            ['坊っちゃん', '夏目漱石', '9784101010021', '1906-04-01', ['小説'], '四国の中学校に赴任した江戸っ子の教師が、校内の騒動に立ち向かう。'],
            ['サピエンス全史', 'ユヴァル・ノア・ハラリ', '9784309226712', '2016-09-08', ['歴史', '科学'], '認知革命、農業革命、科学革命を軸に、人類とその社会の変化をたどる。'],
            ['Clean Code', 'Robert C. Martin', '9784048930598', '2017-12-18', ['技術書'], '関数やクラスの具体例から、読みやすく保守しやすいコードの書き方を学ぶ。'],
            ['嫌われる勇気', '岸見一郎・古賀史健', '9784478025819', '2013-12-13', ['自己啓発'], '青年と哲人の対話を通じ、対人関係や自由をめぐるアドラー心理学の考え方を紹介する。'],
            ['火花', '又吉直樹', '9784163902302', '2015-03-11', ['小説'], '若手漫才師と先輩芸人の交流を通じ、笑いに向き合う二人の生き方を描く。'],
            ['FACTFULNESS', 'ハンス・ロスリング', '9784822289607', '2019-01-11', ['ビジネス', '科学'], '世界を見誤る思い込みを取り上げ、データに基づいて考える方法を解説する。'],
            ['コンテナ物語', 'マルク・レビンソン', '9784822251468', '2007-01-18', ['ビジネス', '歴史'], 'コンテナ輸送の普及が港湾、物流コスト、世界貿易を変えた歴史をたどる。'],
        ];

        DB::transaction(function () use ($user, $genreIds, $books) {
            foreach ($books as $index => [$title, $author, $isbn, $date, $genres, $description]) {
                $book = Book::firstOrCreate(['isbn' => $isbn], [
                    'user_id' => $user->getKey(),
                    'title' => $title,
                    'author' => $author,
                    'published_date' => $date,
                    'description' => $description,
                    'image_url' => 'https://placehold.co/200x300/e2e8f0/475569?text='.($index + 1),
                ]);
                $ids = [];
                foreach ($genres as $genre) {
                    $ids[] = $genreIds[$genre] ?? throw new RuntimeException("ジャンル「{$genre}」が見つかりません。");
                }
                $book->genres()->sync($ids);
            }
        });
    }
}
