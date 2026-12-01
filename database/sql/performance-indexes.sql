-- Índices opcionais para MariaDB 11.8, sobre o esquema Frota 1.0.8 já instalado.
-- Execute com o banco de destino selecionado. Pode ser reaplicado.

-- Estado operacional e períodos em aberto; última posição de cada instalação e trajeto manual.
CREATE INDEX IF NOT EXISTS ix_reserva_veiculo_tipo_fim
  ON reservas (veiculo_id, situacao, tipo, fim, inicio);
CREATE INDEX IF NOT EXISTS ix_posicao_instalacao_captura
  ON posicoes_rastreamento (instalacao_id, capturado_em, id);
CREATE INDEX IF NOT EXISTS ix_pm_viagem_ocorrencia
  ON posicoes_manuais (viagem_id, ocorrido_em, id);

-- Listagens por unidade e situação, com paginação pelo ID.
CREATE INDEX IF NOT EXISTS ix_solicitacao_unidade_situacao_id
  ON solicitacoes (unidade_id, situacao, id);
CREATE INDEX IF NOT EXISTS ix_chamado_unidade_situacao_id
  ON chamados (unidade_id, situacao, id);

-- Agregados financeiros por veículo e situação.
CREATE INDEX IF NOT EXISTS ix_despesa_veiculo_situacao_valor
  ON despesas (veiculo_id, situacao, valor);
CREATE INDEX IF NOT EXISTS ix_despesa_veiculo_situacao_data_valor
  ON despesas (veiculo_id, situacao, data_despesa, valor);
CREATE INDEX IF NOT EXISTS ix_multa_veiculo_situacao_valor
  ON multas (veiculo_id, situacao, valor);

-- Listagem da auditoria por ator, notificações por destinatário e rotas implementadas no menu.
CREATE INDEX IF NOT EXISTS ix_auditoria_ator_id
  ON auditoria (ator_usuario_id, id);
CREATE INDEX IF NOT EXISTS ix_nd_usuario_oculta_evento
  ON notificacao_destinatarios (usuario_id, oculta_em, evento_id);
CREATE INDEX IF NOT EXISTS ix_rota_metodo_implementada
  ON rotas_sistema (metodo_http, implementada);

ANALYZE TABLE reservas, posicoes_rastreamento, posicoes_manuais, solicitacoes,
  chamados, despesas, multas, auditoria, notificacao_destinatarios, rotas_sistema;
