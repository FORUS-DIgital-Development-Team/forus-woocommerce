FROM node:24-bookworm-slim
WORKDIR /app
RUN npm install --omit=dev --no-fund --no-audit express@5.1.0 jose@6.1.2
COPY api.mjs shop-signin-pilot.ts ./
USER node
CMD ["node","--experimental-strip-types","api.mjs"]
