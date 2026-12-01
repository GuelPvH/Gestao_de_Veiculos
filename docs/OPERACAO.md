# Instalação e operação

## Preparação

Prepare uma cópia de trabalho separada. Instale uma versão do PHP compatível com composer.json, o Composer e uma versão do Node compatível com o Vite definido no projeto. Como alternativa, utilize os estágios do Dockerfile. Crie o arquivo privado .env a partir dos exemplos e configure APP_KEY, URL, ambiente, banco e transporte de e-mail. Mantenha os valores privados fora do controle de versão. Em instalações existentes, preserve a chave da aplicação, pois os dados cifrados dependem dela.

O banco de domínio é mantido por SQL versionado e patches; DatabaseSeeder não cria dados institucionais. Não trate `artisan migrate` como instalador completo. Consulte database/sql/manifest.json, baselines/ e patches/ e os scripts explícitos de manutenção. A aplicação exige esquema 1.0.8; fleet:check-schema valida e não aplica patches.

## Docker

O arquivo Compose principal define a aplicação, worker-auth, worker-security e o agendador, que compartilham um volume de armazenamento. O arquivo de sobreposição destina-se ao desenvolvimento, enquanto compose.local.yml adapta a execução local. Ao preparar produção, confira quais arquivos Compose serão carregados para não aplicar configurações de desenvolvimento indevidamente.

Após preparar banco e configuração em um ambiente próprio:

```sh
docker compose -f docker-compose.yml build
docker compose -f docker-compose.yml up -d
```

Por padrão, o serviço web publica a porta 8080 na interface local. Para permitir acesso externo, configure o intermediário de acesso, a proteção TLS e a URL da instalação no .env.

### Vercel

Em **Settings → Environment Variables**, defina `APP_ENV=production`, `PORT=8080`, `APP_URL=https://<seu-dominio>`, `FLEET_TRUSTED_PROXIES=*`, `LOG_CHANNEL=stderr` e `SESSION_SECURE_COOKIE=true` nos ambientes em que o contêiner será implantado (Production e/ou Preview) e faça um novo deploy. Quando `VERCEL=1` ou `VERCEL_ENV` está definido, `LOG_CHANNEL` já assume `stderr`, `SESSION_SECURE_COOKIE` assume `true`, `SESSION_DRIVER` assume `cookie` e `DB_EMULATE_PREPARES` assume `true` por padrão, mas definir explicitamente em produção evita divergências. A Vercel encaminha para a porta `80` se `PORT` não estiver definida no projeto; usar `8080` mantém o Apache em uma porta não privilegiada. O Apache e a checagem de saúde (`/up`) usam a mesma variável, e os cabeçalhos `X-Forwarded-*` da Vercel garantem geração de assets e links em `https://`.

Ative também **Deployment Protection** (Vercel Authentication) nos **Preview Deployments** no painel da Vercel para impedir que robôs ou acessos antigos acordem contêineres de pré-visualização. Observe que, embora os formulários e o PHP em contêiner aceitem anexos de até 10 MB, o proxy padrão da Vercel limita o corpo de requisições HTTP a 4,5 MB. Como o disco local do contêiner é efêmero na Vercel, configure `FLEET_PRIVATE_DISK=s3` (com provedor compatível com S3/R2 e pacote Flysystem S3 instalado) caso queira persistir anexos, CNHs, logotipo e exportações entre reinícios.

Para o MariaDB em São Paulo, `vercel.json` fixa a região da aplicação em `gru1`. Configure também:

| Variável                               | Valor    | Efeito                                                        |
| -------------------------------------- | -------- | ------------------------------------------------------------- |
| `SESSION_DRIVER`                       | `cookie` | Guarda a sessão do Laravel em cookies cifrados.               |
| `DB_PERSISTENT`                        | `true`   | Reutiliza conexões PDO por processo Apache.                   |
| `DB_EMULATE_PREPARES`                  | `true`   | Reduz viagens ao banco em consultas parametrizadas.           |
| `FLEET_SESSION_ACTIVITY_WRITE_SECONDS` | `180`    | Agrupa atualizações da última atividade da sessão de negócio. |

Ao trocar o driver de sessão, os usuários precisam entrar novamente. A sessão de negócio continua sendo validada na tabela `sessoes`. Ao dimensionar as conexões do banco, considere até 15 processos Apache por contêiner e a possibilidade de várias instâncias simultâneas.

A Vercel pula a verificação de esquema no boot. Antes de implantar, execute `php artisan fleet:check-schema` em um ambiente com acesso ao banco de destino. Com o esquema 1.0.8 validado, aplique [`database/sql/performance-indexes.sql`](../database/sql/performance-indexes.sql) no MariaDB 11.8 (por exemplo, na aba **SQL** do phpMyAdmin, com o banco da aplicação selecionado). O script pode ser reaplicado e atualiza as estatísticas das tabelas.

## Verificação após implantação

```sh
php artisan fleet:check-schema
php artisan fleet:worker-health auth-mails
php artisan fleet:worker-health security-mails
php artisan fleet:delivery-health
```

Execute essas verificações no ambiente da aplicação. Confira as respostas de /up e /entrar, o acesso autorizado aos dados e a persistência dos arquivos. Reserve as operações de teste para homologação. O funcionamento dos processos não comprova a entrega de e-mails: verifique o transporte configurado, a caixa de saída e o resultado de cada entrega. Com MAIL_MAILER=log, as mensagens são registradas em vez de enviadas por SMTP.

## Filas e sessões

Cache e filas usam MySQL na configuração Compose; sessões ficam em arquivos no volume compartilhado. Workers consomem auth-mails e security-mails com timeout de 60 segundos e retry_after de 120 segundos. Scheduler executa relay e supervisão. Redis não é requisito obrigatório dessa configuração.

## Backup e recuperação

Mantenha cópias do banco, dos arquivos privados, da configuração e das chaves em local protegido. Antes de usar backup.sh, verify-backup.sh ou recover.sh, leia as instruções e as condições de execução de cada script. Teste a restauração em ambiente isolado e confira os relacionamentos, os anexos e a versão do esquema. Um erro de interface, por si só, não justifica restaurar ou recriar o banco de produção. Esta análise não executou cópia de segurança, migração ou recuperação, nem verificou as políticas de retenção do provedor.

## Diagnóstico

| Falha                       | Verificação                                                                          |
| --------------------------- | ------------------------------------------------------------------------------------ |
| Aplicação não inicia        | Versão do esquema, credenciais, conectividade e logs do entrypoint.                  |
| E-mails atrasados           | Scheduler, workers, fila/outbox, transporte e health checks.                         |
| Sessões inconsistentes      | Volume compartilhado, chave, permissões de arquivos e validade de sessão de negócio. |
| Página sem assets           | Build Vite, manifesto e imagem implantada.                                           |
| Erro de conflito            | Recarregar registro; conferir versão e transições permitidas.                        |
| Download ausente            | Metadados, arquivo privado, storage e autorização vigente.                           |
| Monitoramento desatualizado | Data e fonte da posição, rastreador e integração efetiva.                            |

Não cole .env, credenciais, tokens ou mensagens pessoais em relatórios públicos. Registre horário, módulo, identificador não sensível e erro reproduzível.

---

[Voltar ao índice](README.md) · Referência: 09/11/2026.
