CREATE ROLE 'distribution_gateway', 'distribution_publisher', 'distribution_commercial',
            'distribution_authorizer', 'distribution_recovery', 'distribution_witness';

GRANT SELECT ON distribution_state.projection TO 'distribution_gateway', 'distribution_publisher',
    'distribution_commercial', 'distribution_authorizer', 'distribution_recovery', 'distribution_witness';
GRANT SELECT ON distribution_continuity.events TO 'distribution_gateway', 'distribution_publisher',
    'distribution_commercial', 'distribution_authorizer', 'distribution_recovery', 'distribution_witness';
GRANT UPDATE ON distribution_state.projection TO 'distribution_publisher', 'distribution_commercial',
    'distribution_authorizer', 'distribution_recovery';
GRANT INSERT ON distribution_state.projection TO 'distribution_recovery';
GRANT INSERT ON distribution_continuity.events TO 'distribution_publisher', 'distribution_commercial', 'distribution_authorizer';
