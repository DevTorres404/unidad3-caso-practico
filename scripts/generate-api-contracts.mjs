import fs from 'node:fs';
import path from 'node:path';

// Public contracts are aggregated by the gateway. Internal contracts stay in the owning service.
const event = { organizer_id: 'uuid', title: 'string', description: '?string', category: 'CONCERT|SPORTS|SHOW', venue_name: 'string', venue_address: 'string', starts_at: 'date-time', ends_at: 'date-time' };
const section = { name: 'string', category: 'VIP|GENERAL|TRIBUNA', price_cents: 'integer', currency: '?string', rows_count: 'integer', seats_per_row: 'integer' };
const contracts = {
  'events-service': [
    ['get', '/events', 'Catálogo de eventos', null, 'public', { q: 'string', category: 'CONCERT|SPORTS|SHOW', page: 'integer' }],
    ['post', '/events', 'Crear evento (ADMIN en gateway)', event],
    ['get', '/events/{eventId}', 'Detalle de evento', null, 'public'],
    ['put', '/events/{eventId}', 'Actualizar evento (ADMIN en gateway)', { ...Object.fromEntries(Object.entries(event).filter(([k]) => k !== 'organizer_id').map(([k,v]) => [k, '?'+v.replace('?', '')])), status: '?DRAFT|PUBLISHED|CANCELLED|COMPLETED' }],
    ['delete', '/events/{eventId}', 'Eliminar o cancelar evento (ADMIN en gateway)'],
    ['get', '/events/{eventId}/sections', 'Localidades del evento', null, 'public'],
    ['post', '/events/{eventId}/sections', 'Crear localidad (ADMIN en gateway)', section],
    ['put', '/events/{eventId}/sections/{sectionId}', 'Actualizar localidad (ADMIN en gateway)', section],
    ['delete', '/events/{eventId}/sections/{sectionId}', 'Eliminar localidad (ADMIN en gateway)'],
  ],
  'availability-service': [
    ['get', '/events/{eventId}/seats', 'Consultar asientos', null, 'public', { status: 'AVAILABLE|RESERVED|SOLD', section_id: 'uuid' }],
    ['get', '/events/{eventId}/availability/summary', 'Resumen de disponibilidad', null, 'public'],
    ['post', '/internal/seats/reserve', 'Bloquear asientos de forma atómica', { event_id: 'uuid', booking_id: 'uuid', user_id: 'uuid', seat_ids: 'uuid[]', expires_at: 'date-time' }, 'internal'],
    ['post', '/internal/seats/confirm', 'Confirmar asientos', { booking_id: 'uuid', seat_ids: 'uuid[]', confirmed_at: 'date-time' }, 'internal'],
    ['post', '/internal/seats/release', 'Liberar asientos', { booking_id: 'uuid', seat_ids: 'uuid[]', reason: 'BOOKING_CANCELLED|BOOKING_EXPIRED|PAYMENT_REJECTED|COMPENSATION|EVENT_CANCELLED' }, 'internal'],
  ],
  'bookings-service': [
    ['post', '/bookings', 'Crear reserva temporal (TTL por defecto: 600 s)', { event_id: 'uuid', seat_ids: 'uuid[]' }, 'idempotent'],
    ['get', '/bookings/{bookingId}', 'Detalle de reserva'],
    ['get', '/users/{userId}/bookings', 'Historial del usuario'],
    ['post', '/bookings/{bookingId}/cancel', 'Cancelar reserva PENDING'],
    ['get', '/bookings/{bookingId}/tickets', 'Entradas de una reserva CONFIRMED'],
    ['get', '/tickets/{ticketCode}', 'Entrada y QR por código'],
    ['get', '/internal/bookings/{bookingId}', 'Consulta interna para pagos', null, 'internal'],
  ],
  'payments-service': [
    ['post', '/payments', 'Registrar pago simulado (rechazo también devuelve 201)', { booking_id: 'uuid', amount_cents: 'integer', currency: 'USD', payment_method: 'SIMULATED_CARD|SIMULATED_WALLET|SIMULATED_TRANSFER', simulation_mode: '?AUTO|APPROVE|REJECT' }, 'idempotent'],
    ['get', '/payments/{paymentId}', 'Detalle de pago'],
    ['get', '/bookings/{bookingId}/payments', 'Historial de pagos de la reserva'],
  ],
};
const auth = [
  ['post', '/auth/login', 'Acceso con usuarios de prueba (contraseña: password)', { email: 'string', password: 'string' }, 'public'],
  ['get', '/auth/me', 'Usuario autenticado'],
];
const quote = value => "'"+String(value).replaceAll('\\', '\\\\').replaceAll("'", "\\'")+"'";
const list = values => '['+values.map(quote).join(', ')+']';
function schema(type) {
  type = type.replace(/^\?/, '');
  if (type === 'uuid[]') return "type: 'array', minItems: 1, maxItems: 10, items: new OA\\Items(type: 'string', format: 'uuid')";
  if (type === 'uuid' || type === 'date-time') return "type: 'string', format: "+quote(type);
  if (type === 'integer') return "type: 'integer', minimum: 1";
  if (type.includes('|') || type === 'USD') return "type: 'string', enum: "+list(type.split('|'));
  return "type: 'string'";
}
const configs = [...Object.entries(contracts), ['api-gateway', [...auth, ...Object.values(contracts).flat().filter(row => row[4] !== 'internal')]]];
for (const [service, rows] of configs) {
  const gateway = service === 'api-gateway';
  const spec = {
    openapi: '3.1.0', info: { title: 'Butaca · '+service, version: '1.0.0' }, servers: [{ url: '/' }], paths: {},
    components: { securitySchemes: { bearerAuth: { type: 'http', scheme: 'bearer' }, internalToken: { type: 'apiKey', in: 'header', name: 'X-Internal-Service-Token' } } },
  };
  function jsonSchema(value) {
    const type = value.replace(/^\?/, '');
    if (type === 'uuid[]') return { type: 'array', minItems: 1, maxItems: 10, items: { type: 'string', format: 'uuid' } };
    if (type === 'uuid' || type === 'date-time') return { type: 'string', format: type };
    if (type === 'integer') return { type, minimum: 1 };
    if (type.includes('|') || type === 'USD') return { type: 'string', enum: type.split('|') };
    return { type: 'string' };
  }
  let php = `<?php\nnamespace App\\OpenApi;\nuse OpenApi\\Attributes as OA;\n\n#[OA\\Info(title: ${quote('Butaca · '+service)}, version: '1.0.0')]\n#[OA\\Server(url: '/')]\n#[OA\\SecurityScheme(securityScheme: 'bearerAuth', type: 'http', scheme: 'bearer')]\n#[OA\\SecurityScheme(securityScheme: 'internalToken', type: 'apiKey', in: 'header', name: 'X-Internal-Service-Token')]\nclass ApiSpec\n{\n`;
  rows.forEach(([method, route, summary, body, access, query = {}], index) => {
    const parameters = [...route.matchAll(/\{(\w+)\}/g)].map(([,name]) => `new OA\\Parameter(name: ${quote(name)}, in: 'path', required: true, schema: new OA\\Schema(type: 'string'${name === 'ticketCode' ? '' : ", format: 'uuid'"}))`);
    parameters.push("new OA\\Parameter(name: 'X-Correlation-Id', in: 'header', required: false, schema: new OA\\Schema(type: 'string', format: 'uuid'))");
    for (const [name, type] of Object.entries(query)) parameters.push(`new OA\\Parameter(name: ${quote(name)}, in: 'query', required: false, schema: new OA\\Schema(${schema(type)}))`);
    if (access === 'idempotent') parameters.push("new OA\\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\\Schema(type: 'string', maxLength: 128), example: 'intent-001')");
    if (!gateway && !['public','internal'].includes(access) && service !== 'events-service') {
      parameters.push("new OA\\Parameter(name: 'X-User-Id', in: 'header', required: true, schema: new OA\\Schema(type: 'string', format: 'uuid'))");
      parameters.push("new OA\\Parameter(name: 'X-User-Role', in: 'header', required: false, schema: new OA\\Schema(type: 'string', enum: ['USER','ADMIN']))");
    }
    const security = access === 'internal' ? "[['internalToken' => []]]" : gateway && access !== 'public' ? "[['bearerAuth' => []]]" : '[]';
    const success = method === 'post' && (route === '/events' || route.endsWith('/sections') || access === 'idempotent') ? 201 : 200;
    const jsonParameters = [...route.matchAll(/\{(\w+)\}/g)].map(([,name]) => ({ name, in: 'path', required: true, schema: { type: 'string', ...(name === 'ticketCode' ? {} : {format:'uuid'}) } }));
    jsonParameters.push({ name: 'X-Correlation-Id', in: 'header', schema: { type: 'string', format: 'uuid' } });
    for (const [name, type] of Object.entries(query)) jsonParameters.push({ name, in: 'query', schema: jsonSchema(type) });
    if (access === 'idempotent') jsonParameters.push({ name: 'Idempotency-Key', in: 'header', required: true, schema: { type: 'string', maxLength: 128 }, example: 'intent-001' });
    if (!gateway && !['public','internal'].includes(access) && service !== 'events-service') {
      jsonParameters.push({ name: 'X-User-Id', in: 'header', required: true, schema: { type: 'string', format: 'uuid' } });
      jsonParameters.push({ name: 'X-User-Role', in: 'header', schema: { type: 'string', enum: ['USER','ADMIN'] } });
    }
    const operation = { summary, operationId: service.replaceAll('-','_')+'_'+index, security: access === 'internal' ? [{internalToken:[]}] : gateway && access !== 'public' ? [{bearerAuth:[]}] : [], parameters: jsonParameters,
      responses: Object.fromEntries([...new Set([success, ...(method === 'delete' ? [204] : []), ...(access === 'idempotent' ? [200,400] : []), 401,403,404,409,422,503])].map(code => [code,{description: code < 300 ? 'Respuesta correcta' : 'Error RFC 7807'}])) };
    if (body) operation.requestBody = { required: true, content: { 'application/json': { schema: {type:'object', required:Object.keys(body).filter(k => !body[k].startsWith('?')), properties:Object.fromEntries(Object.entries(body).map(([k,v])=>[k,jsonSchema(v)]))} } } };
    (spec.paths['/api/v1'+route] ??= {})[method] = operation;
    const responses = [...new Set([success, ...(method === 'delete' ? [204] : []), ...(access === 'idempotent' ? [200,400] : []), 401,403,404,409,422,503])].map(code => `new OA\\Response(response: ${code}, description: ${quote(code < 300 ? 'Respuesta correcta' : 'Error RFC 7807')})`);
    let requestBody = '';
    if (body) requestBody = `, requestBody: new OA\\RequestBody(required: true, content: new OA\\JsonContent(type: 'object', required: ${list(Object.keys(body).filter(k => !body[k].startsWith('?')))}, properties: [${Object.entries(body).map(([name,type]) => `new OA\\Property(property: ${quote(name)}, ${schema(type)})`).join(', ')}]))`;
    php += `    #[OA\\${method[0].toUpperCase()+method.slice(1)}(path: ${quote('/api/v1'+route)}, summary: ${quote(summary)}, security: ${security}, parameters: [${parameters.join(', ')}]${requestBody}, responses: [${responses.join(', ')}])]\n    public function operation${index}(): void {}\n\n`;
  });
  php += '}\n';
  const root = 'services/'+service;
  fs.mkdirSync(root+'/app/OpenApi', {recursive:true}); fs.writeFileSync(root+'/app/OpenApi/ApiSpec.php', php);
  fs.mkdirSync('docs/openapi', {recursive:true});
  fs.writeFileSync('docs/openapi/'+service+'.json', JSON.stringify(spec,null,2)+'\n');
  fs.mkdirSync(root+'/storage/api-docs', {recursive:true});
  fs.writeFileSync(root+'/storage/api-docs/api-docs.json', JSON.stringify(spec,null,2)+'\n');
  fs.writeFileSync(root+'/config/l5-swagger.php', `<?php\n$config = require base_path('vendor/darkaonline/l5-swagger/config/l5-swagger.php');\n$config['documentations']['default']['api']['title'] = ${quote('Butaca · '+service)};\n$config['documentations']['default']['routes']['api'] = 'api/docs';\n$config['documentations']['default']['paths']['annotations'] = [base_path('app/OpenApi')];\n$config['defaults']['scanOptions']['open_api_spec_version'] = '3.1.0';\n$config['defaults']['scanOptions']['mode'] = 'classic';\nreturn $config;\n`);
}
console.log('Contratos OpenAPI actualizados para los cinco servicios.');
