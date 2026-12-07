# Выкладка на сервер (VPS + Cloudflare)

Схема: посетитель → Cloudflare (HTTPS, кэш, защита) → nginx на VPS → php-fpm → PostgreSQL (только локально).

Инструкция для **Ubuntu 24.04** на Hostings.ge (Грузия). Особенность этого VPS — **UDP полностью закрыт**,
поэтому DNS и время настраиваются по TCP (шаг 1). На обычном VPS (Hetzner и т. п.) шаг 1 не нужен.

Везде ниже замените:
- `<IP>` — IP сервера;
- `example.ge` — ваш домен (или поддомен);
- `deploy` — имя пользователя на сервере, если хотите другое.

Команды выполняются **на сервере**, если не сказано иначе. Пароли и ключи никуда не пересылайте.

---

## 0. Первый вход

С вашего компьютера (WSL). Если SSH-ключа ещё нет — `ssh-keygen -t ed25519`.

```bash
ssh-copy-id root@<IP>      # один раз, если хостинг выдал пароль; дальше вход по ключу
ssh root@<IP>
```

## 1. DNS и время без UDP

Обычные DNS-запросы идут по UDP — без них не работают `apt`, `git`, `composer`. Переводим DNS на TCP
(DNS-over-TLS к Cloudflare 1.1.1.1):

```bash
mkdir -p /etc/systemd/resolved.conf.d
cat > /etc/systemd/resolved.conf.d/dns-over-tls.conf <<'EOF'
[Resolve]
DNS=1.1.1.1#cloudflare-dns.com 1.0.0.1#cloudflare-dns.com
DNSOverTLS=yes
Domains=~.
EOF

ln -sf /run/systemd/resolve/stub-resolv.conf /etc/resolv.conf
systemctl restart systemd-resolved

resolvectl query github.com     # должен вернуть IP-адреса
```

Если `resolvectl query` не отвечает — запасной вариант: заставить систему спрашивать DNS по TCP.

```bash
rm /etc/resolv.conf
printf 'nameserver 1.1.1.1\nnameserver 1.0.0.1\noptions use-vc\n' > /etc/resolv.conf
getent hosts github.com         # должен вернуть IP
```

Время. NTP тоже работает по UDP, поэтому берём время у хоста VMware:

```bash
apt update
apt install -y open-vm-tools
vmware-toolbox-cmd timesync enable
timedatectl set-timezone Asia/Tbilisi
date                            # время должно быть правильным
```

Если `timesync enable` выдаёт ошибку или время неверное — синхронизация по HTTPS:
`apt install -y htpdate`, затем в `/etc/default/htpdate` указать `HTP_SERVERS="www.cloudflare.com www.google.com"`
и `systemctl restart htpdate`.

## 2. Обновления, пользователь, SSH, файрвол

```bash
apt upgrade -y

# Пользователь для работы вместо root
adduser deploy
usermod -aG sudo deploy
mkdir -p /home/deploy/.ssh
cp /root/.ssh/authorized_keys /home/deploy/.ssh/
chown -R deploy:deploy /home/deploy/.ssh
chmod 700 /home/deploy/.ssh && chmod 600 /home/deploy/.ssh/authorized_keys
```

**Не закрывая текущее окно**, в новом терминале на своём компьютере проверьте: `ssh deploy@<IP>`, затем `sudo whoami` → `root`.
Только если вход работает — запрещаем пароли и вход под root:

```bash
cat > /etc/ssh/sshd_config.d/00-hardening.conf <<'EOF'
PasswordAuthentication no
PermitRootLogin no
EOF
sshd -t && systemctl restart ssh
sshd -T | grep -E "^(permitrootlogin|passwordauthentication) "   # оба no
```

Файрвол — открыты только SSH, 80 и 443:

```bash
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw enable
ufw status
```

Дальше всё под пользователем `deploy` (`ssh deploy@<IP>`), команды с `sudo`.

## 3. Пакеты

```bash
sudo apt install -y nginx postgresql postgresql-contrib \
    php8.3-fpm php8.3-cli php8.3-pgsql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip \
    composer git unzip

php -v          # 8.3
psql --version  # 16
```

## 4. База данных

Пароль базы — длинный и случайный (hex без спецсимволов, чтобы не было проблем с кавычками):

```bash
openssl rand -hex 24      # скопируйте результат — он пойдёт в .env
```

```bash
sudo -u postgres psql -c "CREATE ROLE camera_catalog LOGIN PASSWORD 'ВСТАВЬТЕ_ПАРОЛЬ';"
sudo -u postgres createdb -O camera_catalog camera_catalog
sudo -u postgres psql -d camera_catalog -c "CREATE EXTENSION IF NOT EXISTS pg_trgm;"
```

PostgreSQL по умолчанию слушает только `localhost` — снаружи база недоступна, так и оставляем.

## 5. Проект

```bash
sudo mkdir -p /var/www/camera-picker
sudo chown deploy:deploy /var/www/camera-picker
git clone https://github.com/Ronikia/camera-picker.git /var/www/camera-picker
cd /var/www/camera-picker
```

**Если репозиторий приватный** — нужен deploy-ключ (доступ только на чтение к одному репозиторию):

```bash
ssh-keygen -t ed25519 -f ~/.ssh/github_deploy -N ""
cat ~/.ssh/github_deploy.pub
# GitHub → репозиторий → Settings → Deploy keys → Add deploy key (Allow write access — НЕ отмечать)
cat >> ~/.ssh/config <<'EOF'
Host github.com
    IdentityFile ~/.ssh/github_deploy
EOF
git clone git@github.com:Ronikia/camera-picker.git /var/www/camera-picker
```

Настройки:

```bash
cp .env.example .env
nano .env
```

В `.env`: `APP_ENV=prod`, `APP_DEBUG=0`, `DB_PASSWORD=` — пароль из шага 4. Остальное как в примере.

```bash
chmod 640 .env
sudo chgrp www-data .env        # php-fpm (www-data) читает .env, остальные — нет
```

Зависимости, таблицы, каталог:

```bash
composer install --no-dev --optimize-autoloader
php scripts/migrate.php
php scripts/import.php data/import/     # импорт каталога, проценты соответствия посчитаются сами
```

`composer seed` на сервере **не запускайте** — там устаревшие тестовые данные.

## 6. HTTPS: сертификат Cloudflare Origin

Сертификат для участка Cloudflare → сервер. Бесплатный, на 15 лет.

1. Cloudflare → ваш домен → **SSL/TLS → Origin Server → Create Certificate**.
2. Оставьте «Generate private key and CSR with Cloudflare», хосты `example.ge` и `*.example.ge`, срок 15 лет → **Create**.
3. Cloudflare покажет **Origin Certificate** и **Private Key**. Ключ показывается **один раз** — не закрывайте страницу,
   пока не сохраните оба на сервере:

```bash
sudo mkdir -p /etc/ssl/cloudflare
sudo nano /etc/ssl/cloudflare/origin.pem    # вставить Origin Certificate целиком, с BEGIN/END
sudo nano /etc/ssl/cloudflare/origin.key    # вставить Private Key целиком
sudo chmod 600 /etc/ssl/cloudflare/origin.key
```

## 7. nginx

Сначала замените `example.ge` в `deploy/nginx/camera-picker.conf` на свой домен (можно прямо на сервере через `nano`).

```bash
cd /var/www/camera-picker
sudo cp deploy/nginx/cloudflare-real-ip.conf /etc/nginx/snippets/
sudo cp deploy/nginx/camera-picker.conf /etc/nginx/sites-available/camera-picker
sudo ln -s /etc/nginx/sites-available/camera-picker /etc/nginx/sites-enabled/
sudo rm /etc/nginx/sites-enabled/default
sudo nginx -t                   # syntax is ok / test is successful
sudo systemctl reload nginx
```

Проверка с самого сервера (в обход Cloudflare):

```bash
curl -k --resolve example.ge:443:127.0.0.1 https://example.ge/api/use-cases | head -c 200
```

Должен прийти JSON со сценариями.

### Обновление конфига nginx

`deploy.sh` конфиг nginx **не трогает**. Если изменился `deploy/nginx/camera-picker.conf` (например, добавились адреса
страниц `/cameras/`, `/lenses/`), после `git pull` скопируйте его вручную, подставив домен:

```bash
DOMAIN=example.ge   # ваш домен
cd /var/www/camera-picker
sed "s/example\.ge/$DOMAIN/g" deploy/nginx/camera-picker.conf | sudo tee /etc/nginx/sites-available/camera-picker >/dev/null
sudo nginx -t && sudo systemctl reload nginx
```

## 8. Cloudflare: DNS и режим SSL

1. **DNS → Records → Add record**: тип `A`, имя `@` (или поддомен), IPv4 — `<IP>`, **Proxy status: Proxied** (оранжевое облако).
   Если есть `www` — ещё запись `CNAME` `www` → `example.ge`, тоже Proxied.
2. **SSL/TLS → Overview**: режим **Full (strict)**.
3. **SSL/TLS → Edge Certificates**: включить **Always Use HTTPS**.

Через 1–5 минут откройте `https://example.ge` — каталог должен работать.

## 9. Бэкап базы

Каждую ночь в 3:30 — дамп в `~/backups`, хранятся последние 7 дней:

```bash
crontab -e
```

Добавить строку:

```
30 3 * * * /var/www/camera-picker/deploy/backup.sh
```

Проверить сразу: `/var/www/camera-picker/deploy/backup.sh && ls -lh ~/backups`.
Копии лежат на том же сервере — раз в какое-то время скачивайте их к себе:
`scp deploy@<IP>:backups/*.dump .` (с вашего компьютера).

## 10. Обновление сайта

У себя: коммит и `git push`. На сервере:

```bash
cd /var/www/camera-picker && deploy/deploy.sh
```

Скрипт делает `git pull`, `composer install`, миграции и перезапуск php-fpm.
Если менялись CSS/JS — в Cloudflare **Caching → Configuration → Purge Everything**, иначе посетители до недели видят старые файлы.

Новые данные каталога: положить JSON в `data/import/`, закоммитить, на сервере после `deploy.sh`:
`php scripts/import.php data/import/`.

---

## Если что-то не работает

| Симптом | Где смотреть |
|---|---|
| `Could not resolve host`, `Temporary failure in name resolution` | DNS, шаг 1: `resolvectl query github.com` |
| Cloudflare: ошибка **521** | nginx не отвечает: `sudo systemctl status nginx`, `sudo ufw status` (открыт ли 443) |
| Cloudflare: ошибка **526** | неверный сертификат на сервере: шаг 6, пути в конфиге nginx |
| **502 Bad Gateway** | php-fpm: `sudo systemctl status php8.3-fpm`, лог `sudo tail /var/log/nginx/error.log` |
| API отвечает `Internal server error` | `sudo tail /var/log/php8.3-fpm.log`, `sudo tail /var/log/nginx/error.log`; проверьте `.env` и права на него |
| Страница открывается, но старый CSS/JS | Cloudflare → Purge Everything, в браузере Ctrl+F5 |
