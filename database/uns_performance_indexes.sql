-- Optional UNS performance indexes for live command center workloads.
-- Run this once against the vitacity database if the indexes are not already present.

CREATE INDEX idx_predictions_prediction_for ON ai_predictions(prediction_for);
CREATE INDEX idx_predictions_zone_prediction_for ON ai_predictions(zone_id, prediction_for);
CREATE INDEX idx_actions_zone_created_at ON ai_actions(zone_id, created_at);
CREATE INDEX idx_alerts_status_created_at ON alerts(status, created_at);
CREATE INDEX idx_alerts_zone_created_at ON alerts(zone_id, created_at);
CREATE INDEX idx_complaints_zone_created_at ON complaints(zone_id, created_at);
CREATE INDEX idx_locations_zone_speed_time ON user_locations(zone_id, speed, timestamp);
CREATE INDEX idx_zone_congestion_zone_level_time ON zone_congestion(zone_id, congestion_level, timestamp);
CREATE INDEX idx_incidents_zone_type_time ON traffic_incidents(zone_id, incident_type, timestamp);
CREATE INDEX idx_uns_decisions_zone_predicted_for ON uns_decisions(zone_id, predicted_for);
CREATE INDEX idx_uns_decisions_level_created ON uns_decisions(congestion_level, created_at);
CREATE INDEX idx_uns_feedback_zone_time ON uns_feedback_loop(zone_id, evaluation_timestamp);
CREATE INDEX idx_uns_agent_logs_agent_time ON uns_agent_logs(agent_name, created_at);
CREATE INDEX idx_user_gps_logs_zone_time ON user_gps_logs(zone_id, timestamp);
