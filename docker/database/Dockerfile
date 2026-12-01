FROM mysql:26.7
# Container interno apenas para manutenção CLI (db-tools), sem serviço exposto.
# hadolint ignore=DL3002
USER root
RUN microdnf install -y python3.12 && microdnf clean all
ENTRYPOINT ["python3.12"]
