const ApiService = Shopware.Classes.ApiService;

/**
 * The plugin's own channel routes. Errors are passed on unchanged: the request inside of them contains the
 * webhook URL, so callers must neither log nor show them (see describeError() of the channel-form helper).
 */
export default class MuwaTeamsChannelApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = '_action/muwa/teams-channel') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'muwaTeamsChannelApiService';
    }

    save(payload) {
        return this.post('save', payload);
    }

    sendTestMessage(id) {
        return this.post('test', { id });
    }

    /**
     * @returns {Promise<Object<string, ('ok'|'unreadable')>>} keyed by channel id
     */
    async getStatuses() {
        const response = await this.httpClient.get(`${this.getApiBasePath()}/status`, {
            headers: this.getBasicHeaders(),
        });

        return ApiService.handleResponse(response).statuses;
    }

    async post(action, payload) {
        const response = await this.httpClient.post(`${this.getApiBasePath()}/${action}`, payload, {
            headers: this.getBasicHeaders(),
        });

        return ApiService.handleResponse(response);
    }
}
