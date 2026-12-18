# XServer レンタルサーバーへの設置

## 公開先とPHP

新アプリ専用のHTTPSホストと新規データベースを用意します。下記の例は専用ドメインのルートで動かす構成です。ホスト名、パス、DB名、SMTPの接続先は契約したサーバーパネルの値に置き換えます。

```text
/home/サーバーID/専用ドメイン/
  inspection-app/    アプリ本体、.env、vendor、resources/forms、storage
  public_html/       public/ の内容と、専用の index.php
```

サーバーパネルでPHP 8.4系を選択し、SSLとHTTPS転送を有効にします。認証後の応答が他の利用者に配信されないよう、このホストでは動的ページのサーバーキャッシュを無効にします。CLIのPHPも8.4系を指定します。現行の対応バージョンとコマンドパスは契約サーバーの情報で確認できます。[XServerのPHP設定](https://www.xserver.ne.jp/manual/man_program_php_ver.php)／[コマンドパス](https://www.xserver.ne.jp/manual/man_program_soft.php)

## 初回設置

1. アプリ一式を非公開の `inspection-app` に置きます。ローカルの `.env`、SQLite、キャッシュ、テストデータ、バックアップ、Gitの管理領域はアップロード対象から外します。
2. サーバーパネルで専用のDBと専用利用者を作成します。`deploy/xserver.env.example` を非公開の `.env` にコピーし、本番URL、ホスト、DB、SMTP、通知先を設定します。ファイルのパーミッションは所有者だけが読み書きできる設定にします。
3. `APP_KEY` は新環境で1回だけ生成します。バックアップには別の十分長い乱数を `INSPECTION_BACKUP_KEY` に設定し、両方の鍵をサーバーとは別の保管先に保管します。`PROVISION_PASSWORD` には保守用の個別の長い値を設定します。一般向け登録を閉じておく設定は `PUBLIC_COMPANY_REGISTRATION=false` です。
4. アプリ直下で以下を実行します。例中の `php` と `composer` はPHP 8.4系で動くコマンドを示します。PHP拡張、PDF生成用GD、ZIPのAES暗号化、MySQLへの接続を確認します。Laravelが書き込む `storage` と `bootstrap/cache` を実行ユーザーの書き込み対象にします。
5. `public/` の内容を `.htaccess` ごと専用ホストの `public_html/` にコピーし、公開側の `index.php` を `deploy/public-index.php` で置き換えます。本体側の `public/` は項目定義やアプリの起動に使用するため保持します。サブドメインで公開ディレクトリの深さが異なる場合は、公開側の `$applicationRoot` を実際の非公開パスに合わせてください。

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
composer check-platform-reqs --no-dev
php artisan key:generate --force
php artisan migrate --force
php artisan optimize
```

`/up`、`/` と `/manifest.webmanifest` を確認します。次に保守担当が `/provision` で最初の会社と会社管理者を登録し、登録案内の到着、案内メールのリンクから開く `/first-login` での確認コード受信、本人が設定したパスワードでのログイン、顧客登録を確認します。通知メールのリンクは本番のHTTPSホストで開きます。

CSVとPDFの生成はサーバー全体で同時に2件までです。`INSPECTION_EXPORT_CONCURRENCY` で上限を設定できます。各PHPプロセスが同じ `storage/framework` を使用します。枠が埋まっている間は追加の出力要求に再試行を案内します。

## Cronと日次バックアップ

サーバーパネルのCronに、毎分「PHP 8.4系のCLIの絶対パス、非公開ディレクトリのartisanの絶対パス、schedule:run」を指定します。以下の例では `/usr/bin/php8.4` を使用しています。Cronの通知先を設定し、アプリの失敗通知先は `INSPECTION_ALERT_EMAIL` に設定します。[XServerのCron設定](https://www.xserver.ne.jp/manual/man_program_cron.php)

```sh
/usr/bin/php8.4 /home/サーバーID/専用ドメイン/inspection-app/artisan schedule:run
```

スケジュールは共有・引継ぎの通知を短時間のワーカーで処理し、毎日日本時間2時に `inspection:backup` を実行します。バックアップはDBと `storage/app/private` の添付ファイルをAES-256で暗号化します。復号後のハッシュと件数を照合してから当日分を確定し、日本時間の当日を含む14日分を保管します。同日再実行は当日分の更新です。既定の保管先は公開領域外の `storage/backups` です。`INSPECTION_BACKUP_PATH` で専用の非公開保管先、`DB_DUMP_BINARY` で契約サーバーのダンプコマンドを指定できます。初回は手動実行してダンプ権限とディスク空き容量も確認してください。

バックアップは保管先ごとに排他ロックを取り、前回中断した処理の専用一時ディレクトリを次回の実行開始時に回収します。手動実行とCronが重なった場合、後から起動した処理は作業領域に触れず終了します。旧版からの更新時は、一度Cronを止め、旧版のバックアップとダンプコマンドの終了を確認してから、新版で `php artisan inspection:backup --cleanup-legacy` を1回実行し、Cronを再開します。このオプションは旧版の一時ディレクトリも検査します。他のファイルが混在する場合は警告するので保守担当者が内容を確認してください。

## 復旧と更新

1. 外部からアクセスできない復旧環境に、空の専用DBと非公開の添付ディレクトリを用意します。メール送信・Cron・キューワーカーは停止します。
2. 保管した鍵で対象日のZIPを復号し、`database.sql` を復旧用DBに取り込みます。SQLiteの場合は `database.sqlite` を使います。`attachments/` の中身を復旧環境の `storage/app/private/` に配置し、元の `APP_KEY` を設定します。
3. アプリの実際の接続先が復旧用DBであることを確認します。復旧先のアプリで `php artisan migrate --force` を実行し、続けて **`php artisan inspection:finalize-restore`** を実行します。本番設定では接続先を確認して続行します。DBを取り込み直した場合もこの手順を繰り返します。
4. 失効処理の正常終了を確認します。復旧前のログイン状態とパスワード再設定・メール変更の確認コードは失効します。二段階認証の設定は引き継がれます。認証アプリの時刻が合っていれば、復旧直後のコードから1〜2回表示が更新された後に再ログインできます。
5. 新しくログインし、会社・担当顧客・報告書・PDF・添付ファイルを確認してから公開先を切り替え、メール送信・定期処理を再開します。

初回設定方式への更新時は、マイグレーションで既存セッションを一度失効させます。旧版の6桁の初回パスワードを利用していた方は、ログイン画面の「パスワードを再設定」からご自身のパスワードを設定します。設定済みのパスワードと二段階認証は引き継ぎます。

更新時には先にバックアップを取得し、非公開側のコードと公開側のファイルを同じ版で配置します。フロントエンド資材を更新するときは `public/sw.js` のキャッシュ名も更新します。`composer install --no-dev`、`php artisan migrate --force`、`php artisan optimize` を実行します。`APP_KEY` とバックアップ鍵は初回の値を引き継ぎます。

一般利用者・会社管理者の二段階認証は、別の自社の会社管理者が本人確認のうえ解除できます。社内で復旧できない場合は、保守担当者が契約上の本人確認を行い、SSHから `php artisan inspection:recover-mfa ログインID --operator=担当者識別子 --verified` を実行します。実行者と対象・日時を記録し、本人へ通知します。
