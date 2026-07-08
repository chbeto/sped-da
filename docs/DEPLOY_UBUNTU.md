# Deploy do serviço XML → PDF em uma VM Ubuntu

Este repositório é uma biblioteca PHP (não tem servidor HTTP embutido). Para o
n8n conseguir chamar "envie o XML, receba o PDF", este projeto inclui um
pequeno serviço HTTP em `api/public/index.php`, empacotado em Docker, que:

- recebe o XML (NFe, CTe, CTeOS, MDFe ou BPe) no corpo de um `POST`;
- identifica o tipo de documento automaticamente;
- gera o DANFE/DACTE/DAMDFE/DABPE e devolve o PDF na resposta.

Como o n8n está em outra máquina, essa API roda numa VM Ubuntu separada e é
acessada pela rede (HTTP).

## 1. Pré-requisitos na VM Ubuntu

```bash
sudo apt-get update
sudo apt-get install -y docker.io docker-compose-v2 git
sudo systemctl enable --now docker
sudo usermod -aG docker "$USER"   # relogue depois disso
```

> Se `docker-compose-v2` não existir na sua versão do Ubuntu, use a
> alternativa clássica: `sudo apt-get install -y docker-compose` e troque
> `docker compose` por `docker-compose` (com hífen) em todos os comandos
> abaixo.
>
> Se o `apt-get install` reclamar de "Unable to locate package" para
> qualquer um dos pacotes, ele **não instala nenhum** dos pacotes daquela
> linha — rode `docker --version` e `docker compose version` depois para
> confirmar que os dois ficaram disponíveis antes de seguir em frente.

## 2. Baixe o código

```bash
git clone https://github.com/chbeto/sped-da.git
cd sped-da
git checkout claude/n8n-xml-pdf-ubuntu-rpsmob   # ou master, após o merge
```

## 3. Configure

```bash
cp .env.example .env
# edite o .env e defina API_KEY com um valor forte, ex:
openssl rand -hex 32
```

O `.env` controla:
- `APP_PORT`: porta exposta na VM (padrão 8080).
- `API_KEY`: chave exigida no cabeçalho `X-Api-Key`. Sem ela, qualquer
  máquina que enxergue a porta consegue gerar PDFs.

## 4. Suba o serviço

```bash
docker compose up -d --build
```

Teste localmente na própria VM. Primeiro confira se algo respondeu na porta:

```bash
docker compose ps
curl http://localhost:8080/health
```

O `health` deve responder `{"status":"ok"}`. Se der "Connection refused",
o container não subiu — rode `docker compose logs` para ver o erro.

Para testar a geração do PDF, use a chave que está no seu `.env` (não copie
o valor manualmente, deixe o shell ler o arquivo pra evitar erro de digitação):

```bash
set -a; source .env; set +a

curl -X POST \
  -H "X-Api-Key: $API_KEY" \
  --data-binary @examples/nfe/fixtures/mod55-nfe_4.xml \
  http://localhost:8080/pdf \
  -o teste.pdf
```

`teste.pdf` deve abrir normalmente como o DANFE da nota de exemplo.

## 5. Libere o acesso a partir do servidor do n8n

Se houver firewall (`ufw`), libere apenas o IP do servidor onde o n8n roda:

```bash
sudo ufw allow from IP_DO_SERVIDOR_N8N to any port 8080 proto tcp
```

Evite abrir a porta para `0.0.0.0/0`. Se a VM estiver exposta na internet,
o recomendado é colocar um Nginx/Caddy na frente com HTTPS (Let's Encrypt) e
restringir por IP/VPN além da API key.

## 6. Configure o node HTTP Request no n8n

- **Method**: `POST`
- **URL**: `http://IP_DA_VM:8080/pdf`
- **Headers**: `X-Api-Key: <valor do API_KEY definido no .env da VM>`
- **Body**: `Raw` / `Content-Type: application/xml`, conteúdo = o XML recebido
  pelo workflow (binário ou string).
- **Response Format**: `File` (para o node tratar a resposta como binário
  PDF em vez de tentar interpretar como JSON/texto).

Se preferir, também é possível enviar o XML como `multipart/form-data` no
campo `file`, ou como campo de formulário `xml` — o serviço aceita os três
formatos.

## 7. Atualizando o serviço depois de mudanças no código

```bash
cd sped-da
git pull
docker compose up -d --build   # ou "docker-compose" se estiver usando a versão clássica
```

## Referência rápida da API

| Rota          | Método | Descrição                                             |
|---------------|--------|--------------------------------------------------------|
| `/health`     | GET    | Checagem de disponibilidade (não exige API key).       |
| `/pdf` ou `/` | POST   | Recebe o XML e devolve o PDF (`application/pdf`).      |

Parâmetros opcionais:
- `?tipo=nfe\|cte\|cteos\|mdfe\|bpe` força o tipo de documento, caso a
  detecção automática (pelo elemento raiz do XML) não seja suficiente.

Erros são devolvidos como JSON, por exemplo:

```json
{"error": "XML inválido: não foi possível interpretar o documento enviado."}
```
