# Producao na Hostinger VPS

Este projeto ja esta preparado para rodar em producao com dominio proprio, HTTPS e rotas amigaveis do Laravel, desde que o deploy use o diretorio public como raiz do site e o proxy repasse os headers padrao.

## Dominio

No hPanel da Hostinger:

1. Aponte o dominio lojagerencia.com.br para o IP publico da VPS.
2. Aponte o subdominio www para o mesmo IP.
3. Aguarde a propagacao antes de emitir o SSL.

## Arquivo de ambiente do servidor

Use [../.env.production.example](../.env.production.example) como base para o .env da VPS.

Valores obrigatorios para o site:

1. APP_ENV=production
2. APP_DEBUG=false
3. APP_URL=https://www.lojagerencia.com.br
4. APP_FORCE_HTTPS=true
5. APP_FORCE_ROOT_URL=true
6. TRUSTED_PROXIES=*
7. SESSION_DOMAIN=.lojagerencia.com.br
8. SESSION_SECURE_COOKIE=true

Essas variaveis fazem duas coisas importantes:

1. geram URLs e redirects sempre com https://www.lojagerencia.com.br
2. permitem que o Laravel reconheca corretamente HTTPS quando estiver atras do Nginx ou proxy da VPS

## Nginx

Prefira o script [../deploy/hostinger/install-nginx-site.sh](../deploy/hostinger/install-nginx-site.sh). Ele usa o diretorio real do projeto, detecta se o SSL ja existe e gera a configuracao certa para cada fase do deploy.

O arquivo [../deploy/nginx/lojagerencia.com.br.conf](../deploy/nginx/lojagerencia.com.br.conf) continua util como referencia final de producao, mas ele pressupoe duas coisas:

1. o projeto esta publicado em /var/www/app
2. os certificados do Let's Encrypt ja existem em /etc/letsencrypt/live/lojagerencia.com.br

Se esses dois pontos nao forem verdadeiros, o mais seguro e usar o script.

Pontos que nao podem estar errados:

1. o root precisa terminar em /public
2. a location / precisa ter try_files $uri $uri/ /index.php?$query_string
3. o bloco PHP precisa apontar para o socket correto do php-fpm
4. o dominio sem www deve redirecionar para www

Sem isso, as rotas podem ate existir no Laravel, mas o servidor pode continuar entregando outro app, uma configuracao antiga ou falhar em URLs como /login, /dashboard, /clientes e /vendas.

## Passos de deploy

Assumindo o projeto em /var/www/app:

```bash
cd /var/www/app
composer install --no-dev --optimize-autoloader
npm ci
npm run build
cp .env.production.example .env
php artisan key:generate
php artisan migrate --force
php artisan storage:link
php artisan optimize:clear
php artisan optimize
```

Gere a APP_KEY apenas no primeiro deploy. Se a aplicacao ja estiver em uso, preserve a chave atual.

Se o banco ja estiver populado, ajuste apenas o .env e rode somente os comandos necessarios.

Se preferir um fluxo repetivel, use [../deploy/hostinger/deploy.sh](../deploy/hostinger/deploy.sh):

```bash
cd /var/www/app
chmod +x deploy/hostinger/deploy.sh
./deploy/hostinger/deploy.sh
```

Esse script ja executa:

1. modo manutencao temporario
2. composer install de producao
3. npm ci e build dos assets
4. migrate --force
5. config:cache, route:cache e view:cache

Depois do deploy da aplicacao, publique o Nginx com:

```bash
cd /var/www/app
chmod +x deploy/hostinger/install-nginx-site.sh
sudo ./deploy/hostinger/install-nginx-site.sh
```

Se o SSL ainda nao existir, o script cria um site HTTP temporario para o Certbot. Depois de emitir o certificado, rode o mesmo script novamente para ativar o bloco HTTPS final.

Se voce quiser a sequencia completa de provisionamento da VPS via SSH, use [hostinger-vps-comandos.md](hostinger-vps-comandos.md).

## Permissoes

Garanta escrita para o usuario do Nginx/PHP-FPM em:

1. storage
2. bootstrap/cache

Exemplo comum no Ubuntu:

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
```

## SSL

No Ubuntu com Nginx:

```bash
sudo apt update
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d lojagerencia.com.br -d www.lojagerencia.com.br
cd /var/www/app
sudo ./deploy/hostinger/install-nginx-site.sh
```

Depois valide:

```bash
sudo nginx -t
sudo systemctl reload nginx
```

## Fila e tarefas agendadas

Se o sistema usar fila em producao, configure um worker permanente. Exemplo simples com systemd:

```bash
php artisan queue:work --sleep=3 --tries=3 --timeout=90
```

Para tarefas agendadas:

```bash
* * * * * cd /var/www/app && php artisan schedule:run >> /dev/null 2>&1
```

## Backups por empresa

O agendador executa `backup:empresas` diariamente às 2h no fuso configurado na aplicacao. Configure o cron acima; sem ele, o backup diario nao sera executado. Confira com `php artisan schedule:list` e monitore os logs e o horario da ultima copia no painel. O comando retorna erro se alguma empresa falhar, mas nao envia notificacao automatica.

Administradores podem gerar e baixar copias da propria empresa na tela Backups, confirmando sua senha de acesso. Cada ZIP usa AES-256 e tem uma senha propria da empresa, disponivel na mesma tela. Baixe regularmente os arquivos para outro local e guarde a senha separadamente. A senha depende da `APP_KEY`: preserve a senha antiga antes de alterar essa chave, pois ela sera necessaria para abrir copias anteriores.

As copias ficam em `storage/app/private/backups`, fora do diretorio publico. Copias com mais de cinco dias sao removidas somente apos outra copia da empresa ser gerada e verificada com sucesso. Um backup apenas na mesma VPS nao protege contra perda do servidor. Erros de leitura, imagens ausentes ou caminhos de imagens antigos/externos impedem a geracao e devem ser corrigidos; os detalhes ficam no log. O servidor precisa de suporte a ZIP AES-256 no PHP.

O arquivo contem cadastros, estoque, vendas, financeiro operacional, dados basicos dos usuarios e imagens locais vinculadas. Senhas, chaves de integracao, sessoes, payloads de integracao, assinaturas, faturas da plataforma e eventos webhook nao sao incluidos. Ele nao e um backup completo do banco ou do servidor. Configure tambem um backup independente da plataforma inteira. Ao acrescentar tabelas ou dados operacionais ao sistema, atualize e teste explicitamente o escopo do backup e da restauracao.

### Recuperacao assistida em ambiente isolado

O comando abaixo reconstrói os dados de uma loja **apenas fora de producao**, em banco MySQL, MariaDB ou SQLite vazio e armazenamento publico isolado. Nao sobrescreve uma loja existente nem mescla dados em producao. Antes de usá-lo, prepare uma instalacao separada com `APP_ENV` diferente de `production`, banco e diretorio de arquivos exclusivos, as mesmas migracoes do backup e sem seeders ou dados existentes. Confira duas vezes a conexao e o armazenamento: o comando grava no ambiente configurado.

```bash
php artisan migrate --force
php artisan backup:restaurar-isolado /caminho/para/backup.zip --confirmar-ambiente-isolado
```

O comando pede a senha do ZIP de forma interativa, valida o manifesto e os hashes e interrompe a restauracao se o banco estiver preenchido ou as migracoes divergirem. Em caso de erro no banco, a transacao e revertida e os arquivos criados sao removidos. Teste os dados e imagens restaurados antes de qualquer recuperacao real. Senhas de usuarios sao substituidas por valores aleatorios; papeis, assinaturas e chaves devem ser reconfigurados pelo operador. A incorporacao em um banco de producao existente exige reconciliacao assistida de identificadores, relacoes e cobrancas; este comando nao faz essa mescla.

## Checklist final

1. www.lojagerencia.com.br abre com cadeado HTTPS
2. o login redireciona para /dashboard sem trocar para http
3. refresh em rotas internas como /clientes e /vendas continua funcionando
4. php artisan route:list executa sem erro no servidor
5. php artisan optimize executa sem erro no servidor