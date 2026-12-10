# Prompt para el siguiente chat (fase D)

Copiar desde la línea siguiente y pegar en un chat nuevo de Claude Code abierto en `C:\sis-inventario-ti\SW-INV-TI-PHP`.

---

Continúa el proyecto Inventario TI con la **fase D: unir duplicados y calidad de datos**. Lee primero `docs/FASE_D.md` (decisiones tomadas, qué existe, qué falta y cuidados), el comienzo de `docs/ESTADO.md`, `docs/ARQUITECTURA.md` y `docs/GLOSARIO.md`. Las fases A, B y C están desplegadas.

Cómo empezar:
1. Revisa `git status` y si `main` está al día con `origin/main`.
2. Hazme las siete «Decisiones por tomar» de `docs/FASE_D.md`, una por una, con su contexto y tu recomendación. No programes hasta cerrarlas.
3. Trabaja en el orden propuesto en ese documento. Reutiliza lo que ya une marcas, catálogos y componentes; no crees un segundo mecanismo.

Proyecto:
- `backend/`: PHP 8.5 y Symfony 8.1 (FrankenPHP) sobre Oracle Database 21c, sin ningún otro motor. `frontend/`: React 19, MUI 7 e i18next (es, en, it). Solo herramientas gratuitas.
- Solo Docker: no hay PHP, Python ni Node en el equipo. En Git Bash, `MSYS_NO_PATHCONV=1` y `pwd -W` para las rutas de Docker.
- Código en inglés y por capas: dominio, casos de uso, repositorios y controladores delgados; el SQL, explícito y solo en `Infrastructure/`. Documentación, commits y textos en español.
- Los códigos de error `{"detail": "<CÓDIGO>"}` no cambian; los nuevos se traducen en `api_errors` de los tres idiomas.
- Toda acción usa `#[Autenticado]`. Seguridad en dos capas: `Alcance` en la aplicación y VPD en Oracle (`PoliticasVpd`).
- Toda escritura lleva idempotencia, versión de fila, auditoría y, cuando toca un equipo, kardex. El kardex nunca se modifica.
- Toda escritura se anuncia por Mercure, y una pantalla que carga datos usa `useLiveRefresh` o `useLiveTick`.
- Cada rol ve solo lo que trabaja: sin menús, botones apagados ni avisos de permisos.

Reglas que no cambian:
- **Red:** solo Wi-Fi. Antes de desplegar, descargar o hacer push, comprueba con `Get-NetAdapter` que no hay cable activo. Nada corporativo: ni la CA de la red, ni escaneos, ni configuraciones en la LAN.
- **Producción es el único entorno.** Nunca levantes QA. Las pruebas no tocan datos reales y limpian lo que crean. Si algo exige borrar o restaurar datos, o detener el sistema (como `backend/herramientas/qa/e2e.sh`), pregúntame antes.
- **Git** como J4GS10, sin coautores, con commits por tema y sin incluir `img-errores/`.
- No imprimas secretos ni versiones `deploy/.env`.
- No lances subagentes si no te lo pido.

Pruebas:
- Por lote, solo estáticas: PHPStan, unitarias, tsc, eslint y vitest.
- La suite de integración completa, una sola vez al final, en primer plano y en grupos de 60 a 90 pruebas: de una vez, el equipo la corta por falta de memoria. Los comandos están en `README.md`.
- Al terminar, actualiza la documentación, haz los commits, despliega con `backend/herramientas/desplegar.sh` y comprueba producción. Dime qué quedó sin verificar.
