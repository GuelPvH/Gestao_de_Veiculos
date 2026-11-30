## Resumo

<!-- Descreva objetivamente o que este PR altera e por quê. -->

## Tipo de mudança

- [ ] Correção de bug (`fix`)
- [ ] Nova funcionalidade (`feat`)
- [ ] Refatoração / desempenho (`refactor` / `perf`)
- [ ] Infraestrutura / CI / dependências (`ci` / `build` / `chore`)
- [ ] Documentação (`docs`)

## Checklist de qualidade

- [ ] Formatação conferida (`composer format:check` e `npm run format:check`)
- [ ] Análise estática aprovada (`composer analyse` / PHPStan `level: max`)
- [ ] Testes executados localmente (`composer test`)
- [ ] Build do frontend validado (`npm run build`)

## Banco de dados e configuração

- [ ] Não altera o esquema SQL versionado em `database/sql/` (ou inclui patch versionado + atualização de manifesto/testes)
- [ ] Não adiciona variáveis obrigatórias sem documentar em `.env.example` e `docs/`
