SCRIPT OFICIAL — DESCRIÇÃO DE IMÓVEIS Lopes Premier | Motor de Análise de Anúncios | Versão final consolidada

Este documento reúne as regras editoriais, comerciais, técnicas e de validação que definimos para o Motor, incluindo geração por inteligência artificial, interpretação de fotografias, metadados, SEO, pesquisa de entorno e prevenção de informações inventadas.

Uma distinção importante: este é o script funcional consolidado, não uma transcrição literal do código PHP atualmente instalado. Para confirmar se todas as regras estão implementadas, seria necessário examinar os arquivos locais do Motor. 1. Objetivo Gerar anúncios imobiliários completos, comercialmente atrativos, naturais e otimizados para mecanismos de busca, utilizando dados estruturados do Prontos, descrição original do corretor, fotografias e pesquisa externa.

A IA deve atuar como redatora imobiliária especializada, não como um sistema que simplesmente enumera características ou descreve fotografias.

O anúncio deve despertar interesse, transmitir informações úteis e incentivar o agendamento de visitas, sem exageros, repetições ou afirmações sem fundamento. 2. Fontes de informação e hierarquia Fonte Utilização API Lopes / Prontos Referência principal para tipologia, área, dormitórios, suítes, banheiros, vagas, finalidade e localização cadastrada. Descrição original Fonte complementar para características internas, acabamentos, distribuição, diferenciais e informações comerciais. Fotografias Identificação e confirmação visual de características, equipamentos, ambientes e estado aparente de conservação. Metadados Informações técnicas disponíveis nos arquivos, incluindo dimensões, orientação e, quando presentes, dados EXIF. Pesquisa web Informações sobre condomínio, entorno, vias, serviços, estabelecimentos e ano de construção.

Os dados estruturados prevalecem para características cadastrais essenciais. Quando houver divergência entre fontes, o Motor deve sinalizar a inconsistência, sem inventar uma solução.

A descrição original não deve ser descartada simplesmente porque uma característica não aparece na API. 3. Título comercial Estrutura preferencial:

Tipo + metragem + dormitórios + vagas + finalidade + bairro.

Exemplo:

Apartamento 59 m², 2 quartos, 2 vagas, locação no Tatuapé

Regras: - Utilizar “quartos” no título e “dormitórios” no corpo. - Incluir vagas quando existentes. - Priorizar títulos objetivos, sem excesso de palavras. - Incluir condomínio quando seu nome agregar valor comercial ou relevância de busca. - Evitar expressões genéricas e adjetivos promocionais sem fundamento. - Não incluir atributos não confirmados. - Evitar barras e separadores artificiais. 4. Primeiro parágrafo — abertura comercial É o trecho de maior importância.

Deve apresentar naturalmente tipo, finalidade, bairro, condomínio relevante, dormitórios, suítes, vagas existentes e diferenciais mais interessantes.

A abertura não deve repetir mecanicamente o título nem transformar características em uma lista.

Regra de metragem: imóveis com área inferior a 60 m² devem apresentar a metragem somente no título. Para imóveis com 60 m² ou mais, a área pode aparecer uma vez na descrição quando contribuir para a apresentação comercial. 5. Estrutura recomendada da descrição O anúncio deve, preferencialmente, conter abertura comercial, características do imóvel, condomínio (quando aplicável), localização e entorno (quando houver dados), condição de pet em locação e chamada final. Os títulos abaixo, em maiúsculas, são recomendados; a ordem e a presença de todas as seções não são obrigatórias. Não é preciso criar uma seção para cada categoria do entorno: agrupe as informações com naturalidade para o texto não parecer um relatório.

O IMÓVEL

Descrever distribuição dos ambientes, características privativas, dormitórios, suítes, banheiros, cozinha, sala, sacada, área de serviço, acabamentos e equipamentos relevantes.

Não produzir inventários de cores, móveis e objetos decorativos. Detalhar o que efetivamente agrega valor ao imóvel.

CONDOMÍNIO

Apresentar infraestrutura e áreas comuns: portaria, segurança, piscina, academia, churrasqueira, salão de festas, playground, quadras e outras amenidades existentes.

Não confundir características privativas com equipamentos coletivos. Não atribuir ao condomínio instalações não confirmadas.

DIFERENCIAIS

Destacar características específicas ainda não suficientemente exploradas, como primeira locação, fechadura eletrônica, climatização, móveis planejados ou configuração incomum.

Se não houver conteúdo relevante adicional, não criar a seção artificialmente.

ACEITA PET

Aplicável à locação residencial, utilizando exatamente:

“Mediante consulta ao proprietário.”

VIAS DE ACESSO

Apresentar vias importantes e conexões relevantes para o endereço, preferencialmente quatro ou mais quando existirem.

Mencionar metrô, trem e transporte público quando pertinentes.

SHOPPINGS PRÓXIMOS

Apresentar centros comerciais efetivamente relevantes para a localização, com distâncias aproximadas quando disponíveis.

COMÉRCIOS PRÓXIMOS

Apresentar supermercados, farmácias, padarias, restaurantes, hospitais e serviços. Incluir concentrações comerciais e quantidades por categoria dentro de um raio de 3 km somente quando houver dados que sustentem essa informação.

OPÇÕES DE LAZER

Apresentar parques, centros esportivos, espaços culturais, teatros e outras opções relevantes, preferencialmente quatro quando disponíveis e adequadas à localização.

COLÉGIOS E UNIVERSIDADES

Apresentar instituições de ensino próximas e suas distâncias aproximadas quando verificáveis.

ENCERRAMENTO

Concluir com uma chamada curta e natural para agendamento de visita, sem título próprio.

As seções de entorno não devem ser preenchidas com mensagens como “informações indisponíveis”. Ausências e falhas de pesquisa pertencem ao relatório interno, não ao anúncio. 6. Inteligência artificial e análise das fotografias A IA deve analisar o conjunto de imagens do imóvel, buscando identificar: - Ambientes e sua função. - Distribuição aparente e integração dos espaços. - Revestimentos, armários, bancadas e equipamentos relevantes. - Sacadas, varandas, iluminação e características visíveis. - Áreas comuns e equipamentos de lazer. - Diferenciais que não estejam descritos no cadastro. A IA não deve transformar toda observação visual em afirmação comercial.

Classificação obrigatória das informações: Situação Tratamento Característica claramente visível Pode ser utilizada, respeitando o contexto da imagem. Característica descrita pelo corretor e compatível com as imagens Pode ser aproveitada. Característica ambígua Não afirmar como certeza; sinalizar quando relevante. Característica contraditória Registrar pendência interna. Característica não observável Não deduzir apenas pela aparência.

Exemplos: uma fotografia não comprova que o imóvel nunca foi habitado, que recebe sol da manhã, que tem vista permanente ou que um acabamento é de alto padrão.

Também não comprova que uma churrasqueira fotografada pertence à unidade, em vez de uma área comum, sem contexto adicional. 7. Metadados das fotografias O Motor deve distinguir três grupos de informações.

Metadados técnicos: resolução, largura, altura, formato, proporção, orientação e dados EXIF, quando disponíveis.

Metadados operacionais: identificação da fotografia, imóvel vinculado, ordem da galeria, origem, categoria do ambiente e eventuais descrições associadas.

Metadados semânticos: classificação do ambiente e características visuais identificadas pela IA.

Regras: - Não confundir data de captura ou modificação da fotografia com ano de construção do imóvel. - Não presumir que coordenadas GPS de uma imagem correspondem ao endereço do anúncio. - Não tratar nome de arquivo ou legenda como comprovação suficiente de uma característica contraditória. - Não interpretar ausência de EXIF como erro. - Não alterar arquivos originais durante a análise. - Não utilizar dados pessoais ou técnicos irrelevantes na descrição pública. Os metadados ajudam a organizar e interpretar as fotografias, mas não substituem a confirmação das características essenciais do imóvel. 8. Pesquisa de entorno A pesquisa deve utilizar o endereço do imóvel, bairro, condomínio e referências relevantes da descrição original.

O Motor deve procurar informações em fontes públicas, utilizando a integração disponível, sem depender exclusivamente de uma chave do Google Maps.

As informações encontradas devem ser classificadas por categoria e relevância geográfica.

Distâncias devem ter base verificável. Quando existirem coordenadas, a distância em linha reta pode ser calculada por Haversine, desde que não seja apresentada como distância de percurso.

Quando não houver base para uma distância, o Motor pode mencionar o estabelecimento sem número, desde que sua pertinência à região esteja confirmada.

A pesquisa deve evitar estabelecimentos fechados, endereços ambíguos e locais distantes apresentados como se estivessem imediatamente próximos.

Se a pesquisa falhar, o relatório interno deve identificar as seções incompletas. Não gerar textos artificiais para preencher espaços vazios. 9. Controle de qualidade editorial A validação deve verificar: 1. Fidelidade dos dados essenciais ao cadastro. 2. Ausência de contradições entre seções. 3. Ausência de repetições de informações com outras palavras. 4. Clareza, naturalidade e utilidade comercial. 5. Presença das seções obrigatórias aplicáveis. 6. Coerência entre descrição original, fotografias e dados estruturados. 7. Ausência de afirmações inventadas. 8. Ausência de informações de indisponibilidade no anúncio. 9. Chamada final curta e apropriada. 10. Extensão dentro da faixa obrigatória. A descrição final deve ter obrigatoriamente entre 1.800 e 2.500 caracteres, contando espaços e títulos das seções. A redação deve mirar cerca de 2.100 caracteres, dentro da faixa recomendada de 1.950 a 2.300. A faixa deve ser atingida com informações relevantes e confirmadas: não inventar fatos, não repetir informações e não usar frases vazias apenas para alcançar o mínimo.

A validação também não deve rejeitar indiscriminadamente palavras comuns ou construções naturais. Seu objetivo é impedir erros reais, não tornar o texto burocrático. Linguagem comercial e benefícios razoáveis derivados de fatos confirmados são permitidos (por exemplo: cozinha integrada favorece a convivência; sacada amplia o uso social; proximidade do comércio traz praticidade; metrô e vias próximas destacam a mobilidade). Bloqueiam a publicação somente: descrição vazia ou fora da faixa de tamanho; contradição com o cadastro; área, dormitórios, suítes, banheiros, vagas, negociação, tipo ou bairro incorretos; comodidade, equipamento ou estrutura sem confirmação; nome de condomínio, estação ou estabelecimento ausente dos dados; distância inventada ou diferente da pesquisa de entorno; garantia indevida sobre pet, mobília ou condição do imóvel; e texto quebrado ou que não seja um anúncio. Ordem das seções, seção opcional ausente, repetição moderada, pontuação e estilo geram apenas avisos internos. 10. SEO e metadados do anúncio O Motor deve separar três elementos:

Título comercial: destinado à apresentação do imóvel nos portais e no site.

Descrição comercial: texto natural, organizado segundo o roteiro oficial, voltado ao cliente.

Metadados SEO: informações técnicas para mecanismos de busca, que não devem aparecer artificialmente no corpo do anúncio.

Os metadados SEO devem contemplar, quando disponíveis: Campo Regra SEO title Tipo, negociação, características principais e localização, sem excesso de palavras-chave. Meta description Resumo objetivo dos atributos comerciais e da localização. URL / slug Endereço legível, estável e associado ao identificador do imóvel. Texto alternativo das imagens Descrição objetiva do ambiente efetivamente fotografado. Dados estruturados Tipo de imóvel, endereço, características, oferta e demais informações compatíveis com o padrão utilizado pelo site. Canonical Indicar a URL principal quando houver páginas duplicadas ou alternativas.

O SEO não deve provocar repetição artificial de “apartamento no Tatuapé”, “locação no Tatuapé” ou expressões semelhantes.

A geração de metadados SEO não autoriza modificar automaticamente o site ou os portais. Essa publicação depende da integração correspondente. 11. Ano de construção Para apartamentos e imóveis em condomínios edilícios, pesquisar o ano de construção.

O resultado deve ser apresentado separadamente, para atualização cadastral, não dentro da descrição comercial.

Uma fonte pública razoável pode servir como referência. Quando o ano não puder ser identificado, registrar a pendência sem inventar a informação. 12. Fluxo operacional do Motor 1. Consultar API Lopes / Prontos Extrair dados cadastrais, descrição e fotografias

2. Analisar fontes e metadados Identificar ambientes, diferenciais e inconsistências

3. Pesquisar condomínio e entorno Localização, estabelecimentos, acessos e ano de construção

4. Gerar título, descrição e SEO Aplicar roteiro editorial e selecionar informações relevantes

5. Validar resultado Fidelidade factual, contradições, repetições e completude

6. Entregar relatório Texto original, texto otimizado, metadados e pendências internas

O Motor deve reutilizar resultados válidos de pesquisas anteriores quando os dados não tiverem mudado, evitando chamadas pagas desnecessárias. 13. Regras finais de publicação O anúncio não deve conter: - Informações inventadas ou contraditórias. - Repetições excessivas de atributos. - Inventários fotográficos sem valor comercial. - Mensagens sobre falhas de pesquisa. - Referências bibliográficas ou explicações sobre o funcionamento da IA. - Afirmações de superioridade ou localização sem fundamento. - Textos genéricos inseridos apenas para aumentar o tamanho. O relatório interno, por outro lado, deve apresentar as pendências relevantes, a origem das informações utilizadas e o resultado das verificações.
