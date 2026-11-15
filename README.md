# STEP 3 現在の状態（2026-11-15）

指定フロントエンド依存とbasic版resourcesを導入済みです。Viteビルド・配信、Laravel初期画面は確認済み。業務画面はバックエンド未実装です。詳細は親ディレクトリoutputs/BookShelf_STEP3_作業報告.mdを参照してください。

# BookShelf 書籍レビューアプリ

## STEP 2の記録（2026-11-15）

ユーザーの指示により、PHP 8.5／MySQL 8.4を維持してSailのビルド・起動を検証しました。
講師がこの構成を正式承認したという意味ではありません。

- PHP 8.5.12、Laravel 10.50.4、MySQLサーバー8.4.13、phpMyAdmin 5.2.3が起動しています。
- Laravel: `http://localhost`、phpMyAdmin: `http://localhost:8080`。両方HTTP 200を確認しました。
- LaravelからMySQLへ接続し、バージョン・DB名を読み取り確認済み。`laravel` DBのテーブル数は0です。
- 標準テストは2件・2 assertionsで失敗なし。ただし1件にPHP非推奨警告があります。
- 警告: `config/database.php:62` の `PDO::MYSQL_ATTR_SSL_CA` はPHP 8.5で非推奨。修正・抑制していません。
- Laravel 10の公式PHP対応範囲は8.1〜8.3です。今回の起動確認はPHP 8.5の公式サポートやアプリ全体の互換性を示すものではありません。
- Composerのプラットフォーム要件チェックは成功。監査はLaravel本体に5件の報告があり終了コード1です。依存更新はしていません。
- Bladeの旧取得先は現在のリポジトリへリダイレクトされます。現在の取得先は `coachtech-prepared-file/Preparedblade-mockcase-BookShelf`、実在ブランチは小文字の `basic` です。READMEまで調査済みで、取り込みは行っていません。
- npm／Tailwind CSS／Alpine.js／formsの導入、Vite起動、提供resourcesの移入は未実施です。
- マイグレーション、シーディング、機能実装、Git操作は行っていません。

起動はこのディレクトリで `./vendor/bin/sail up -d`、状態確認は `./vendor/bin/sail ps`。
停止する場合は `./vendor/bin/sail stop` を使えます。データ削除は不要です。
初回ビルドは `./vendor/bin/sail build` で約10分かかりました。

参考: [Laravel公式サポート表](https://laravel.com/framework/docs/10.x/releases)、[PHP公式PDO MySQL定数](https://www.php.net/pdo-mysql)、[提供BladeのREADME](https://github.com/coachtech-prepared-file/Preparedblade-mockcase-BookShelf/blob/basic/README.md)。

## STEP 1 作業時点の記録（履歴、2026-11-15）

案件シートのシート3・4を参照してLaravel 10の初期プロジェクトを作成しました。
現段階では機能実装・DB設計は行っていません。以下の保留事項があるため、環境構築は未完了です。

- Laravel: 10.50.4、Laravel Sail: 1.70.0（composer.lockで固定）。
- 作成用コンテナ: `laravelsail/php82-composer:latest`、実測PHP 8.2.16。
- `compose.yaml`のPHP 8.5／MySQL 8.4はSailによる自動生成値です。講師へのバージョン確認は未了のため、ビルド・起動していません。
- `.env`と`.env.example`のDB設定はシート4の指定どおりです。`APP_KEY`は作成時に自動生成済みで、`.env.example`には含めません。
- phpMyAdminのサービス定義を追加済みです。起動・画面確認は未実施です。
- 提供Bladeの取得先は `coachtech-prepared-blade-list/Preparedblade-mockcase-BookShelf` と `coachtech-prepared-file/Preparedblade-mockcase-BookShelf` の記載差異があり、取得・差し替えを保留しています。
- Sailの起動待ちのため、npm・Alpine.js・Tailwind CSS・formsのインストール、設定生成、Vite起動は未実施です。
- マイグレーションとシーディングは未実行です。`database/`内はLaravelの生成物のみです。
- COACHTECH教材は未確認です。

### 確認できたこと

- Docker Desktopの応答を確認。
- 作成用PHP 8.2コンテナで `php artisan --version`、`php artisan test`（標準2件）、`composer validate --no-check-publish` が成功。
- `WWWUSER="$(id -u)" WWWGROUP="$(id -g)" docker compose config --quiet` が成功。
- `composer audit` はLaravel本体に5件のアドバイザリを報告しました。依存更新や警告の抑制は行っていません。

### 確認後の再開手順

1. 講師の回答に基づきPHP／MySQLのバージョンを確認・調整する。
2. このディレクトリで `./vendor/bin/sail up -d` を実行する。
3. シート4の手順でnpm、Alpine.js、Tailwind CSS、formsを導入・設定する。
4. 確定したBasicブランチのREADMEを確認し、提供resourcesを導入する。
5. `./vendor/bin/sail npm run dev` を実行し、Laravel、MySQL、phpMyAdmin、Viteを確認する。

起動後の想定URLはLaravelが `http://localhost`、phpMyAdminが `http://localhost:8080` です。どちらも未確認です。
`sail`エイリアスはシェル設定を変更せず、当面 `./vendor/bin/sail` を使います。
DB設計後のマイグレーション・初期データ投入は別の指示で実施します。

以下はLaravel配布時のREADMEです。

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
