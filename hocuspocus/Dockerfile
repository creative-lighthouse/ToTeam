# Hocuspocus-Dienst für die Echtzeit-Bearbeitung im Text-Totem von ToTeam
FROM node:22-alpine

WORKDIR /app
ENV NODE_ENV=production

COPY package.json package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund

# server.js + das mit dem Frontend geteilte Editor-Schema
COPY server.js ./
COPY shared ./shared

USER node
EXPOSE 1234
HEALTHCHECK --interval=30s --timeout=5s CMD wget -qO- http://127.0.0.1:1234/health || exit 1
CMD ["node", "server.js"]
