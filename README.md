# BookShelf 書籍レビューアプリ

## アプリケーション概要

BookShelf は、読んだ本の評価や感想を投稿し、他の読者のレビューを参考に次の一冊を探せるアプリです。書籍をジャンルで分類し、気になる本を自分のお気に入り一覧に保存できます。外部アプリケーション向けに、書籍を検索・管理する JSON API も提供します。

[環境構築](#環境構築手順) · [画面とURL](#開発環境url) · [確認用アカウント](#動作確認用アカウント) · [API](#apiエンドポイント一覧) · [テスト](#テスト実行方法)

## 機能一覧

| 機能 | できること |
| --- | --- |
| 認証 | 会員登録・ログイン・ログアウト |
| 書籍 | 一覧（10冊ずつ）・詳細の閲覧、ログイン後の登録、登録者本人による編集・削除 |
| レビュー | 書籍詳細での閲覧・投稿、1〜5の5段階評価、投稿者本人による編集・削除 |
| ジャンル | ログイン後の一覧・詳細・登録・編集・削除。書籍が紐付いているジャンルは削除不可 |
| お気に入り | 書籍のお気に入り登録・解除、自分のお気に入り一覧の閲覧 |
| いいね | 他のユーザーのレビューへのいいね・解除、件数の表示 |
| ランキング | レビューのある書籍を平均評価の高い順に上位10冊まで表示。同点は書籍IDの昇順 |
| REST API | 書籍の一覧・検索・詳細・登録・更新・削除 |

## 使用技術

| 用途 | 技術・バージョン |
| --- | --- |
| 実行環境 | PHP 8.5系、MySQL 8.4系 |
| バックエンド・認証 | Laravel 10.50.4、Laravel Fortify 1.36.2 |
| 画面 | Blade、Tailwind CSS 3.4.19、@tailwindcss/forms 0.5.11、Alpine.js 3.17.5 |
| フロントエンドビルド | Vite 6.4.6、laravel-vite-plugin 1.3.0 |
| 開発環境 | Docker、Docker Compose v2、Laravel Sail 1.70.0、phpMyAdmin |
| テスト・整形 | PHPUnit 10.5.67、Laravel Pint 1.30.4 |

PHP・MySQL は [Compose設定](compose.yaml) と Sail の実行環境に合わせた系列です。ライブラリのバージョンは [composer.lock](composer.lock) と [package-lock.json](package-lock.json) に基づきます。

## ER図

[マイグレーション](database/migrations)で定義した業務用7テーブルを示します。

```mermaid
erDiagram
    users ||--o{ books : registers
    users ||--o{ reviews : posts
    books ||--o{ reviews : receives
    books ||--o{ book_genre : belongs
    genres ||--o{ book_genre : categorizes
    users ||--o{ favorites : saves
    books ||--o{ favorites : saved
    users ||--o{ review_likes : likes
    reviews ||--o{ review_likes : receives
    users {
        bigint id PK
        varchar name
        varchar email UK
        timestamp email_verified_at
        varchar password
        varchar remember_token
        timestamp created_at
        timestamp updated_at
    }
    books {
        bigint id PK
        bigint user_id FK
        varchar title
        varchar author
        char isbn UK
        date published_date
        text description
        varchar image_url
        timestamp created_at
        timestamp updated_at
    }
    genres {
        bigint id PK
        varchar name UK
        timestamp created_at
        timestamp updated_at
    }
    book_genre {
        bigint id PK
        bigint book_id FK
        bigint genre_id FK
        timestamp created_at
        timestamp updated_at
    }
    reviews {
        bigint id PK
        bigint user_id FK
        bigint book_id FK
        tinyint rating
        text comment
        timestamp created_at
        timestamp updated_at
    }
    favorites {
        bigint id PK
        bigint user_id FK
        bigint book_id FK
        timestamp created_at
        timestamp updated_at
    }
    review_likes {
        bigint id PK
        bigint user_id FK
        bigint review_id FK
        timestamp created_at
        timestamp updated_at
    }
```

- `PK` は主キー、`FK` は外部キー、`UK` は単一カラムの一意制約です。
- `book_genre(book_id, genre_id)`、`favorites(user_id, book_id)`、`review_likes(user_id, review_id)` はそれぞれ組み合わせが一意です。
- `reviews.rating` は1〜5です。同じユーザーが同じ本に複数回投稿でき、平均評価には各投稿を1件として反映します。

## 環境構築手順

Git と Docker Compose v2 が使える Docker 環境を用意し、Docker を起動してください。以下は macOS・Linux のシェルを想定しています。既定でホストの 80、3306、5173、8080 番ポートを使います。

> **環境構築の確認範囲**　2026年12月19日に、`vendor/`・`node_modules/`・`.env` のない新規ローカルクローンから環境を構築しました。Composer 依存関係の導入、Sail のビルド・起動、Migration・Seeder、`npm ci` が成功し、Web 画面・API の応答と Vite のアセット配信・HMR 接続を確認しました。既存環境との競合を避けるため、検証には専用のイメージ名・DB・ポートを使用しました。GitHub からの通常クローンと既定ポートでの起動は未検証です。

### 1. リポジトリを取得して環境変数を設定する

```bash
git clone https://github.com/harumizuki/bookshelf.git bookshelf-app
cd bookshelf-app
cp .env.example .env
```

以降は `bookshelf-app` 直下で実行します。`database/seeders/ReviewLikeSeeder.php` が見当たらない場合は、提出対象のブランチを取得しているか確認してください。

[.env.example](.env.example) の既定値を利用します。`.env` の `DB_PASSWORD` はコピーした値を維持してください。コンテナから MySQL に接続するため、`DB_HOST` には Compose のサービス名 `mysql` を指定します。

```dotenv
APP_URL=http://localhost
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=laravel
DB_USERNAME=sail
```

### 2. Composer 依存関係をインストールする

クローン直後は `vendor/bin/sail` がまだありません。初回の依存導入には Composer 用の Docker イメージを使います。Sail は開発依存に含まれるため、開発依存もインストールしてください。

```bash
docker run --rm -u "$(id -u):$(id -g)" \
  -v "$PWD:/var/www/html" -w /var/www/html \
  -e COMPOSER_HOME=/tmp/composer \
  laravelsail/php82-composer:latest composer install --no-interaction
```

ここで使う PHP 8.2 は初回導入用です。以降の Laravel は Sail の PHP 8.5 系で実行します。

### 3. コンテナを起動してキーを生成する

```bash
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail ps
```

初回はイメージのビルドに時間がかかります。`mysql` の状態が `healthy` になるまで待ち、必要に応じて `./vendor/bin/sail ps` で再確認します。

### 4. 新規DBにテーブルと初期データを作成する

接続先がこのアプリ用に用意した空の MySQL データベースであることを確認し、初回に1度だけ実行してください。

```bash
./vendor/bin/sail artisan migrate --seed
```

[DatabaseSeeder](database/seeders/DatabaseSeeder.php) がユーザー5人、ジャンル10件、書籍11冊、レビュー32件、お気に入り19件、いいね48件を登録します。書籍とジャンルの紐付け16件を含め、業務テーブルの合計は141件です。

> **再投入に注意**　上のコマンドでシーディングも完了します。続けて `db:seed` を実行するとレビューが32件追加されます。書籍の登録者は最初のユーザーで決まり、既存書籍のジャンル紐付けも再設定されるため、既存データのあるDBへの投入は避けてください。

### 5. フロントエンドを起動する

```bash
./vendor/bin/sail npm ci
./vendor/bin/sail npm run dev
```

Vite を起動したまま、ブラウザで [書籍一覧](http://localhost/) を開きます。初期データでは1ページ目に10冊、2ページ目に1冊表示されます。

> **npm の警告**　検証時の `npm ci` では、esbuild 0.25.12 の `postinstall` がブロックされたという警告が出ました。追加の許可設定を行わずに、esbuild による TypeScript の変換と Vite の起動・ビルドが成功しました。

作業を終えるときは Vite を起動した端末で Ctrl+C を押し、`./vendor/bin/sail stop` で停止します。次回は `./vendor/bin/sail up -d` と `./vendor/bin/sail npm run dev` で再開できます。

## 開発環境URL

| 画面・サービス | URL | 利用条件 |
| --- | --- | --- |
| トップ・書籍一覧 | [http://localhost/](http://localhost/) ・ [http://localhost/books](http://localhost/books) | 公開 |
| 書籍詳細・レビュー閲覧 | [http://localhost/books/1](http://localhost/books/1) | 公開。初期データの例 |
| ランキング | [http://localhost/ranking](http://localhost/ranking) | 公開 |
| 会員登録 | [http://localhost/register](http://localhost/register) | 未ログイン時 |
| ログイン | [http://localhost/login](http://localhost/login) | 未ログイン時 |
| 書籍登録 | [http://localhost/books/create](http://localhost/books/create) | ログイン必須 |
| ジャンル一覧 | [http://localhost/genres](http://localhost/genres) | ログイン必須 |
| お気に入り一覧 | [http://localhost/favorites](http://localhost/favorites) | ログイン必須 |
| 書籍一覧API | [http://localhost/api/v1/books](http://localhost/api/v1/books) | 公開 |
| phpMyAdmin | [http://localhost:8080](http://localhost:8080) | ローカルのDB管理用 |

## 動作確認用アカウント

[UserSeeder](database/seeders/UserSeeder.php) が作成する開発・採点専用のアカウントです。共通パスワードは `password` です。

| 名前 | メールアドレス |
| --- | --- |
| 山田太郎 | yamada@example.com |
| 鈴木花子 | suzuki@example.com |
| 田中一郎 | tanaka@example.com |
| 佐藤美咲 | sato@example.com |
| 高橋健太 | takahashi@example.com |

空のDBに初期投入した場合、山田太郎が全11冊の登録者です。山田太郎と鈴木花子で同じ書籍の詳細を開くと、書籍の編集・削除ボタンの表示条件を確認できます。

## APIエンドポイント一覧

[書籍API](routes/api.php) の5操作は、書き込みを含めて認証不要です。Web画面の所有者制限は適用されません。ローカルの確認用環境で利用してください。`{book}` には対象の書籍IDを指定します。

| HTTPメソッド | パス | 用途 | 正常時 |
| --- | --- | --- | --- |
| GET | `/api/v1/books` | 書籍一覧・検索 | 200 |
| GET | `/api/v1/books/{book}` | 書籍詳細・ジャンル・レビューの取得 | 200 |
| POST | `/api/v1/books` | 書籍登録 | 201 |
| PUT | `/api/v1/books/{book}` | 書籍の全項目更新 | 200 |
| DELETE | `/api/v1/books/{book}` | 書籍削除 | 204（本文なし） |

### 書籍一覧・検索

| クエリ | 条件 |
| --- | --- |
| `keyword` | タイトルまたは著者の部分一致。255文字以内 |
| `genre_id` | 実在するジャンルの正の整数ID。キーワードと併用すると両方を満たす書籍を返す |
| `page` | 1〜100,000。既定値は1 |
| `per_page` | 1〜100。既定値は20 |

```bash
curl -G 'http://localhost/api/v1/books' --data-urlencode 'keyword=夏目漱石' --data 'per_page=5'
```

一覧は `data`、`links`、`meta` を含むJSONです。平均評価 `reviews_avg_rating` は小数第1位までの数値です。レビューがない書籍は平均が `null`、件数 `reviews_count` が `0` になります。

### 書籍登録・更新

POST・PUT は `Content-Type: application/json` を指定し、本文に次のようなJSONオブジェクトを送信します。

```json
{
  "user_id": 1,
  "title": "書籍登録の確認用サンプル",
  "author": "サンプル著者",
  "isbn": "9781234567897",
  "published_date": "2026-01-15",
  "genres": [1, 2],
  "description": null,
  "image_url": null
}
```

- 必須項目は `user_id`、`title`、`author`、`isbn`、`published_date`、`genres` です。登録者には実在するユーザーIDを指定します。
- ISBN は半角数字13桁の一意な文字列です。出版日は `YYYY-MM-DD` 形式、ジャンルは実在するIDを重複なく1件以上指定します。
- PUT では登録者の変更が可能です。ジャンルは指定した内容に置き換わり、任意の `description` と `image_url` は省略時に `null` になります。
- 登録時は `Location` ヘッダーに詳細APIのURLが入ります。バリデーションエラーは HTTP 422 で日本語のJSONを返します。

## テスト実行方法

モデル単体テスト追加後の回帰テストでは、**全858件が成功**しました。失敗・エラー・スキップは各0件です。

| 実行環境 | 成功件数 | アサーション数 |
| --- | ---: | ---: |
| SQLite・モック系（Unit 3件を含む） | 821 | 9,688 |
| 隔離した MySQL 8.4 | 37 | 147 |
| **合計** | **858** | **9,835** |

Unit 3件のうち2件は、BookShelf 固有のモデル単体テストです。DBに接続せず、`Book` の出版日の変換と、`User` の配列・JSON出力に `password` と `remember_token` が含まれないことを検証します。

**ラインカバレッジ**　2026年12月16日にモデル単体テスト追加前の856件で測定した `app/` 配下のラインカバレッジは **98.36%（539 / 548行）** でした。追加後の858件では再測定していません。

**手順の再現確認**　2026年12月19日には、以下のスクリプトにネットワークの隔離確認と接続先の照合を追加して実行し、当時の全856件（9,824アサーション）が成功しました。

> **PHP 8.5 の警告**　両グループで `config/database.php` の `PDO::MYSQL_ATTR_SSL_CA` に関する非推奨警告が出ました。SQLite・モック系では Laravel Sanctum の `HasApiTokens::createToken()` の引数 `$expiresAt` に関する非推奨警告も出ました。テスト結果への影響は確認されていません。

**MySQL テストは専用DBを初期化します。** [DatabaseTestCase](tests/DatabaseTestCase.php) は `BOOKSHELF_DB_TESTS=1`、`APP_ENV=testing`、設定キャッシュなし、単一の MySQL 接続、実接続先が MySQL 8.4 の `testing` であることを検査します。接続URL・読み書き分離・テーブル接頭辞は使用できません。開発・検証DBでは有効化せず、並列実行もしないでください。

<details>
<summary>隔離した環境で両グループを実行する手順（Bash）</summary>

環境構築後、Sail が起動している状態で、リポジトリ直下の別の端末から実行します。Bash と OpenSSL が必要です。最初にテスト用の画面アセットをビルドします。

```bash
./vendor/bin/sail npm run build
```

以下は隔離実行の手順例です。再現確認時には、各グループの実行前に SQLite の接続先が `:memory:` であること、MySQL では Laravel の接続先DB名とサーバーの UUID が使い捨て MySQL のものと一致することを確認しました。これらの追加チェックは掲載スクリプトに含めていません。

- 起動中の Laravel からイメージIDだけを取得し、テストには新しいコンテナを使います。必要なファイルだけを読み取り専用で渡し、`.env` と設定キャッシュを持ち込みません。
- SQLite は `:memory:` を使用します。MySQL は外部ネットワークに接続しない一時コンテナを作り、そのループバック経由で接続します。データ領域はメモリ上に置き、終了時にこの一時コンテナだけを停止します。

```bash
bash <<'BASH'
set -eu
app=$(WWWUSER="$(id -u)" WWWGROUP="$(id -g)" docker compose ps -q laravel.test)
test -n "$app"
image=$(docker inspect --format '{{.Image}}' "$app")
key="base64:$(openssl rand -base64 32)"
mounts=()
for file in app artisan bootstrap/app.php composer.json composer.lock config \
            database lang phpunit.xml public/build resources routes tests vendor; do
  test -e "$file"
  mounts+=(--mount "type=bind,src=$PWD/$file,dst=/var/www/html/$file,readonly")
done

run_suite() {
  docker run --rm --network "$1" --read-only --entrypoint sh \
    --tmpfs /tmp --tmpfs /var/www/html/storage --tmpfs /var/www/html/bootstrap/cache \
    -w /var/www/html "${mounts[@]}" -e APP_ENV=testing -e APP_KEY="$key" \
    -e APP_URL=http://localhost -e CACHE_DRIVER=array -e SESSION_DRIVER=array \
    -e DB_HOST=127.0.0.1 -e DB_PORT=3306 -e DB_USERNAME=runner \
    -e DB_CONNECTION="$2" -e DB_DATABASE="$3" -e DB_PASSWORD="$4" \
    -e BOOKSHELF_DB_TESTS="$5" "$image" -ec '
      mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
      exec php -d memory_limit=768M vendor/bin/phpunit --do-not-cache-result "$@"
    ' sh "${@:6}"
}

# SQLite・モック系
run_suite none sqlite ':memory:' '' 0 --filter '/^(?!.*DatabaseFoundationTest)/'

# MySQL 専用。新規コンテナが起動しなければ、ここで停止する
pw=$(openssl rand -hex 24)
db=$(docker run -d --rm --network none --tmpfs /var/lib/mysql \
  -e MYSQL_RANDOM_ROOT_PASSWORD=yes -e MYSQL_DATABASE=testing \
  -e MYSQL_USER=runner -e MYSQL_PASSWORD="$pw" mysql:8.4)
trap 'docker stop "$db" >/dev/null' EXIT
test "$(docker inspect --format '{{.HostConfig.NetworkMode}}' "$db")" = none
for i in {1..60}; do
  if docker exec "$db" mysqladmin --protocol=tcp -h127.0.0.1 --silent ping >/dev/null 2>&1; then
    break
  fi
  sleep 1
done
docker exec -e MYSQL_PWD="$pw" "$db" mysql --protocol=tcp -h127.0.0.1 -urunner testing \
  -e 'SELECT DATABASE(), VERSION()'
run_suite "container:$db" mysql testing "$pw" 1 tests/Feature/Database/DatabaseFoundationTest.php
BASH
```

</details>

## 作成者

比嘉 龍一

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
