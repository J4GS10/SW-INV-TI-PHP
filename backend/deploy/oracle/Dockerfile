# Oracle 21c XE con los paquetes del sistema operativo al día (la imagen pública no se actualiza desde 2024).
# El motor es el mismo. Se construye en el servidor al instalar cada versión (desplegar.sh).
FROM gvenzl/oracle-xe:21-slim-faststart
USER root
RUN microdnf -y update && microdnf clean all
USER oracle
