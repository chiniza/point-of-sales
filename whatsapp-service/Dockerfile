# Gateway de WhatsApp por sucursal (whatsapp-web.js + Chromium del sistema).
# En Dokploy corre como servicio interno "whatsapp" (sin puerto publicado):
# solo la app lo alcanza por http://whatsapp:3001 con X-Service-Token.
# Cada sesión vinculada (outlet-{id}) es un Chromium: calcula ~300-600 MB
# de RAM por sucursal conectada (2 sucursales ≈ 0.6-1.2 GB solo WhatsApp).

FROM node:22-bookworm-slim

# Chromium del sistema en vez del que descarga Puppeteer (más chico y
# reproducible); whatsapp-web.js lo usa vía PUPPETEER_EXECUTABLE_PATH.
ENV NODE_ENV=production \
    PUPPETEER_SKIP_DOWNLOAD=true \
    PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true \
    CHROMIUM_PATH=/usr/bin/chromium \
    PUPPETEER_EXECUTABLE_PATH=/usr/bin/chromium \
    HOST=0.0.0.0 \
    PORT=3001 \
    WA_SESSIONS_PATH=/data/sessions

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        chromium \
        ca-certificates \
        dumb-init \
        fonts-liberation \
        fonts-noto-color-emoji \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY package.json package-lock.json patch-wwebjs.js ./
RUN npm ci --omit=dev --no-audit --no-fund
COPY server.js lib.js ./
RUN node patch-wwebjs.js

# Sesiones vinculadas en volumen persistente (whatsapp-sessions en el
# compose): perderlo obliga a re-escanear el QR de cada sucursal.
RUN mkdir -p /data/sessions && chown -R node:node /app /data
USER node
VOLUME ["/data/sessions"]

EXPOSE 3001
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD node -e "fetch('http://127.0.0.1:3001/health').then((r) => process.exit(r.ok ? 0 : 1)).catch(() => process.exit(1))"

ENTRYPOINT ["dumb-init", "--"]
CMD ["node", "server.js"]
