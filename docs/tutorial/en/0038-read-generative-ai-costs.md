### Read generative AI costs (OpenAI, Anthropic)

1. In the console of the provider, an owner of the organization creates an **administration key**
   (Admin keys at OpenAI, Admin API keys at Anthropic). An ordinary API key does not give access to the
   costs. The plugin only calls the cost API: it changes nothing and never reads prompts or answers.
2. **Setup > Plugins > FinOps**, **Cost sources** tab, **Generative AI accounts** card: add an account
   with a name, the entity, the provider, the key and the number of months read. The key is encrypted
   by GLPI and never shown again; an empty field keeps it.
3. **Management > FinOps > Import**, **Read from a generative AI provider** card: click **Read now**.
   The finished days (UTC) arrive with the project or workspace as the account, the model as the
   service and the API key as the resource.
4. **Management > FinOps > Resources**: link each API key or project to a GLPI application. In
   **Allocation**, a rule on the account (project) or on the `api_key_id` tag gives the cost centre.
   Budgets, anomalies and forecasts work as they do for the cloud.
5. Good to know: the providers give identifiers, not names. Some costs have no API key (console use)
   and stay attached to their project. An amount revised by the provider is corrected at the next read,
   except in a closed month. For another provider, import its costs in the FOCUS or CSV format.
