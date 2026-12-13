# Optional: run the service in a container on a Linux mini PC.
# docker run -d --restart=always --network=host -e PACKING_AGENT_KEY=pka_... \
#   -v /var/lib/packing-agent:/data -v /etc/packing-agent:/etc/packing-agent:ro packing-agent
# --network=host keeps the cameras reachable on the LAN; nothing is published.
FROM python:3.12-slim
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg tzdata && rm -rf /var/lib/apt/lists/*
WORKDIR /opt/packing-agent
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY packing_agent ./packing_agent
ENV PACKING_DATA_DIR=/data PACKING_AGENT_CONFIG=/etc/packing-agent/packing-agent.yaml
RUN useradd -r -u 990 packing && mkdir -p /data && chown packing /data
USER packing
STOPSIGNAL SIGTERM
CMD ["python", "-m", "packing_agent"]
